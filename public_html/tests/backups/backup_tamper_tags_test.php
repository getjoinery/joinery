<?php
/** @joinery-test
 * name: backup_tamper_tags
 * tier: safe
 * env: dev-only
 * needs: []
 * timeout: 120
 * covers: [public_html/includes/BackupEnvelope.php, public_html/includes/BackupChain.php, public_html/includes/BackupVerifier.php, maintenance_scripts/sysadmin_tools/backup_envelope.php]
 */
/**
 * Tamper tags on backups (specs/backup_tamper_tags.md).
 *
 * A backup whose data key begins `tagged.` carries an HMAC only the holder of
 * that key can compute: one on every run of a chain's manifest, one in a
 * standalone archive's sidecar. The rules are written twice, in core
 * (BackupEnvelope, BackupChain) and in the standalone shell tool
 * (backup_envelope.php), which loads no site. Every case here is put to both,
 * and the two must give the same answer; one vector is computed a third way,
 * with stock openssl.
 *
 * Nothing here touches a database, a bucket or the live site: keys are made
 * for the test and every file is in a scratch directory under the temp
 * directory.
 *
 * Run: php tests/run.php --filter=backup_tamper_tags
 *
 * @version 1.2 - files in a scratch directory the permission sweep does not touch (an intermittent write refusal)
 * @version 1.1 - declares what it covers
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/BackupChain.php'));

$tools = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools';
$cli   = $tools . '/backup_envelope.php';
// Under the temp directory, not the site's cache: the writers set 0640 on
// what they make, and the host's permission sweep re-owns everything under
// cache to www-data once a minute, so a file the test writes twice could be
// refused the second time.
$work  = harness_owned_scratch_dir('tamper_tags');
harness_defer(function () use ($work) { harness_remove_tree($work); });

$xwing        = new XWing();
$recovery     = random_bytes(XWing::SEED_BYTES);
$recovery_pub = $xwing->publicKey($recovery);
$site         = random_bytes(XWing::SEED_BYTES);
$recipients   = array(array('kind' => 'recovery', 'pub' => $recovery_pub), array('kind' => 'site', 'pub' => $xwing->publicKey($site)));
$private      = $work . '/recovery.key';
file_put_contents($private, base64_encode($recovery));

/** Run a command; [exit status, stdout and stderr]. */
function btt_run($cmd) {
	$out = array(); $rc = 0;
	exec($cmd . ' 2>&1', $out, $rc);
	return array($rc, implode("\n", $out));
}

/** The shell tool's verify-chain over a manifest and a key file's exact bytes. */
function btt_cli_chain(array $manifest, $key_bytes) {
	global $cli, $work;
	$m = $work . '/cli-manifest.json'; $k = $work . '/cli.key';
	file_put_contents($m, BackupChain::encode($manifest));
	file_put_contents($k, $key_bytes);
	return btt_run('php ' . escapeshellarg($cli) . ' verify-chain --manifest ' . escapeshellarg($m) . ' --key-file ' . escapeshellarg($k));
}

/** Core's answer for a chain: true, false, or 'refused'. */
function btt_core_chain(array $manifest, $key_bytes) {
	try {
		return BackupChain::verify_tags($manifest, $key_bytes);
	} catch (BackupTagException $e) {
		return 'refused';
	}
}

/** Both implementations refuse this manifest: core throws, the tool exits 3. */
function btt_both_refuse(array $manifest, $key, $what) {
	list($rc, $out) = btt_cli_chain($manifest, $key . "\n");
	check(btt_core_chain($manifest, $key) === 'refused' && $rc === 3, $what . ' is refused, by core and by the shell tool', 'tool exit ' . $rc . ': ' . $out);
}

/** The shell tool's open; [exit status, output, whether a key file was written, the key]. */
function btt_open($sidecar, $extra = '') {
	global $cli, $work, $private;
	$key_out = $work . '/opened.key';
	@unlink($key_out);
	list($rc, $out) = btt_run('php ' . escapeshellarg($cli) . ' open --sidecar ' . escapeshellarg($sidecar)
		. ' --private ' . escapeshellarg($private) . ' --key-out ' . escapeshellarg($key_out) . ' ' . $extra);
	$wrote = is_file($key_out);
	$key = $wrote ? (string)file_get_contents($key_out) : '';
	@unlink($key_out);
	return array($rc, $out, $wrote, $key);
}

function btt_artifact($name, $bytes, $level = null) {
	$a = array('name' => $name, 'bytes' => $bytes, 'sha256' => hash('sha256', $name . $bytes));
	if ($level !== null) { $a['level'] = $level; }
	return $a;
}

/** A tagged three-run chain. */
function btt_chain($chain_id, array $mint) {
	$m = BackupChain::start($chain_id, 'site', $mint['envelope'], 'no_chain', BackupChain::VERSION);
	for ($seq = 0; $seq < 3; $seq++) {
		$n = str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
		$m = BackupChain::add_run($m, $seq, 0, array(
			'data' => btt_artifact('data-' . $n . '.tar.gz.enc', 1000 + $seq, $seq === 0 ? 0 : 1),
			'code' => btt_artifact('code-' . $n . '.tar.gz.enc', 2000 + $seq, $seq === 0 ? 0 : 1),
			'db'   => btt_artifact('db-' . $n . '.sql.gz.enc', 3000 + $seq),
			'meta' => btt_artifact('meta-' . $n . '.tar.gz.enc', 400 + $seq),
		), $mint['data_key']);
	}
	return $m;
}

// ─────────────────────────────────────────────────────────────────────────────
section('The key says whether a tag is owed');

$mint = BackupEnvelope::mint_tagged('chain-20261130_040000', $recipients);
$key  = $mint['data_key'];
check(strpos($key, 'tagged.') === 0 && strlen((string)base64_decode(substr($key, 7), true)) === 32, 'a tagged key is tagged. and base64 of 32 bytes');
check(BackupEnvelope::key_requires_tags($key) && !BackupEnvelope::key_requires_tags(substr($key, 7)),
	'key_requires_tags reads the prefix');
check(BackupEnvelope::key_requires_tags($key . "\nrest") && BackupEnvelope::key_text($key . "\r\n") === $key . "\r",
	'the key text is a key file up to its first newline, with nothing else trimmed');
check(!BackupEnvelope::key_requires_tags(BackupEnvelope::mint('x', $recipients)['data_key']), 'mint() makes a key that owes none');
check(BackupEnvelope::open($mint['envelope'], $recovery) === $key, 'the tagged key opens from its envelope with the prefix on it');

// A release from before tags decrypts with the key as it always did: it is one
// line, and openssl takes any line as a passphrase.
$plain = $work . '/plain.bin'; $enc = $work . '/plain.enc'; $kf = $work . '/pass.key';
file_put_contents($plain, random_bytes(5000));
file_put_contents($kf, $key);
btt_run('openssl enc -aes-256-cbc -salt -pbkdf2 -pass fd:3 -in ' . escapeshellarg($plain) . ' -out ' . escapeshellarg($enc) . ' 3< ' . escapeshellarg($kf));
list($rc) = btt_run('openssl enc -d -aes-256-cbc -pbkdf2 -pass file:' . escapeshellarg($kf) . ' -in ' . escapeshellarg($enc) . ' -out ' . escapeshellarg($work . '/back.bin'));
check($rc === 0 && hash_file('sha256', $work . '/back.bin') === hash_file('sha256', $plain), 'openssl encrypts and decrypts with a tagged key as its passphrase');
file_put_contents($kf, substr($key, 7));
list($rc) = btt_run('openssl enc -d -aes-256-cbc -pbkdf2 -pass file:' . escapeshellarg($kf) . ' -in ' . escapeshellarg($enc) . ' -out ' . escapeshellarg($work . '/back2.bin'));
// By the contents, not by the exit code: a wrong key leaves an ending openssl
// takes for a valid one about once in 256 tries, and it then exits 0 over garbage.
check($rc !== 0 || hash_file('sha256', $work . '/back2.bin') !== hash_file('sha256', $plain),
	'and the same key with the prefix taken off does not decrypt it');

// ─────────────────────────────────────────────────────────────────────────────
section('One vector, three ways');

$vec_key = 'tagged.' . base64_encode(str_repeat("\x01", 32));
$statement = BackupEnvelope::archive_statement(array('name' => 'site-20261130_040000.tar.gz.enc', 'bytes' => 12345, 'sha256' => str_repeat('ab', 32)));
check($statement === "joinery-backup-archive:v1\nname site-20261130_040000.tar.gz.enc\nbytes 12345\nsha256 " . str_repeat('ab', 32) . "\n",
	'an archive statement is plain lines, one field each');
$stmt_file = $work . '/statement.txt';
file_put_contents($stmt_file, $statement);
list($rc, $mk) = btt_run("printf 'joinery-backup-mac:v1' | openssl dgst -sha256 -mac HMAC -macopt " . escapeshellarg('key:' . $vec_key) . " -r | cut -d' ' -f1");
list($rc2, $by_openssl) = btt_run('openssl dgst -sha256 -mac HMAC -macopt hexkey:' . escapeshellarg(trim($mk)) . ' -r ' . escapeshellarg($stmt_file) . " | cut -d' ' -f1");
check($rc === 0 && $rc2 === 0 && trim($mk) === bin2hex(BackupEnvelope::mac_key($vec_key)), 'stock openssl derives the same tag key', trim($mk));
check(trim($by_openssl) === BackupEnvelope::tag($vec_key, $statement), 'and computes the same tag over the statement', trim($by_openssl));

// ─────────────────────────────────────────────────────────────────────────────
section('A tagged chain verifies, in core and in the shell tool');

$chain = btt_chain('chain-20261130_040000', $mint);
check(count($chain['runs']) === 3 && preg_match('/^[0-9a-f]{64}$/', (string)$chain['runs'][2]['tag']) === 1, 'every run carries a tag');
$expected = "joinery-backup-run:v1\nversion 3\nchain chain-20261130_040000\nseq 1\ntime " . $chain['runs'][1]['time'] . "\nprev " . $chain['runs'][0]['tag'] . "\n"
	. 'artifact code code-0001.tar.gz.enc 2001 ' . $chain['runs'][1]['artifacts']['code']['sha256'] . " 1\n"
	. 'artifact data data-0001.tar.gz.enc 1001 ' . $chain['runs'][1]['artifacts']['data']['sha256'] . " 1\n"
	. 'artifact db db-0001.sql.gz.enc 3001 ' . $chain['runs'][1]['artifacts']['db']['sha256'] . " -\n"
	. 'artifact meta meta-0001.tar.gz.enc 401 ' . $chain['runs'][1]['artifacts']['meta']['sha256'] . " -\n";
check(BackupChain::run_statement($chain, $chain['runs'][1], $chain['runs'][0]['tag']) === $expected,
	'a run statement names the chain, the run, the tag before it and each artifact, kinds in byte order');
list($rc, $out) = btt_cli_chain($chain, $key . "\n");
check(BackupChain::verify_tags($chain, $key) === true && $rc === 0 && trim($out) === 'CHAIN_TAGS=verified', 'the chain verifies in both', $out);
check(BackupChain::verify_tags(BackupChain::decode(BackupChain::encode($chain)), $key) === true, 'and still does after a write and a read');
check(BackupChain::restore_plan($chain, 2)['seq'] === 2, 'the tag changes nothing about how the chain is planned');

// A key file as Windows would save it: the \r is part of the passphrase, and of the tag key, in both.
$cr = BackupEnvelope::mint_tagged('chain-20261130_050000', $recipients);
$cr_chain = btt_chain('chain-20261130_050000', array('envelope' => $cr['envelope'], 'data_key' => $cr['data_key'] . "\r"));
list($rc, $out) = btt_cli_chain($cr_chain, $cr['data_key'] . "\r\n");
check(btt_core_chain($cr_chain, $cr['data_key'] . "\r\n") === true && $rc === 0, 'a key file ending \\r\\n gives the same tag in both', $out);
list($rc, $out) = btt_cli_chain($cr_chain, $cr['data_key'] . "\n");
check(btt_core_chain($cr_chain, $cr['data_key'] . "\n") === 'refused' && $rc === 3, 'and the same key without the \\r is a different key, in both', $out);

// ─────────────────────────────────────────────────────────────────────────────
section('An altered chain is refused');

$alter = function (callable $edit) use ($chain) { $m = $chain; $edit($m); return $m; };
btt_both_refuse($alter(function (&$m) { $m['runs'][1]['artifacts']['data']['bytes'] = 999; }), $key, 'a changed size');
btt_both_refuse($alter(function (&$m) { $m['runs'][1]['artifacts']['db']['sha256'] = str_repeat('0', 64); }), $key, 'a changed hash');
btt_both_refuse($alter(function (&$m) { $m['runs'][2]['artifacts']['code']['name'] = 'code-0001.tar.gz.enc'; }), $key, 'a changed name');
btt_both_refuse($alter(function (&$m) { $m['runs'][1]['artifacts']['data']['level'] = 0; }), $key, 'a changed level');
btt_both_refuse($alter(function (&$m) { $m['runs'][0]['time'] = '2026-01-01T00:00:00Z'; }), $key, 'a changed time');
btt_both_refuse($alter(function (&$m) { $m['version'] = 2; }), $key, 'a changed manifest version');
btt_both_refuse($alter(function (&$m) { $m['chain_id'] = 'chain-20261129_040000'; }), $key, 'a changed chain id');
btt_both_refuse($alter(function (&$m) { unset($m['runs'][1]['artifacts']['meta']); }), $key, 'an artifact taken out of a run');
btt_both_refuse($alter(function (&$m) { array_splice($m['runs'], 1, 1); }), $key, 'a run removed from the middle');
btt_both_refuse($alter(function (&$m) { array_splice($m['runs'], 1, 1); $m['runs'][1]['seq'] = 1; }), $key, 'a run removed from the middle and the rest renumbered');
btt_both_refuse($alter(function (&$m) {
	$a = $m['runs'][1]; $m['runs'][1] = $m['runs'][2]; $m['runs'][2] = $a; $m['runs'][1]['seq'] = 1; $m['runs'][2]['seq'] = 2;
}), $key, 'two runs swapped');
btt_both_refuse($alter(function (&$m) { unset($m['runs'][2]['tag']); }), $key, 'a tag removed');
btt_both_refuse($alter(function (&$m) { foreach ($m['runs'] as &$r) { unset($r['tag']); } }), $key, 'every tag removed');
btt_both_refuse($alter(function (&$m) { $m['runs'] = array(); }), $key, 'a chain with no runs');
btt_both_refuse($alter(function (&$m) { $m['runs'][1]['artifacts']['data']['sha256'] = ''; }), $key, 'an entry with an empty hash');
btt_both_refuse($alter(function (&$m) { $m['runs'][1]['artifacts']['data']['bytes'] = 0; }), $key, 'an entry with no size');
btt_both_refuse($alter(function (&$m) { $m['runs'][1]['artifacts']['data']['name'] = 'data 0001.tar.gz.enc'; }), $key, 'a name with whitespace in it');

// A value that only casts to the number the tag covers is not that number.
btt_both_refuse($alter(function (&$m) { $m['runs'][1]['seq'] = '1'; }), $key, 'a run number that is a string');
btt_both_refuse($alter(function (&$m) { $m['runs'][0]['artifacts']['data']['level'] = false; }), $key, 'a level that is false where the tag covers 0');
btt_both_refuse($alter(function (&$m) { $m['runs'][1]['artifacts']['data']['level'] = '1'; }), $key, 'a level that is a string');
btt_both_refuse($alter(function (&$m) { $m['version'] = '3'; }), $key, 'a manifest version that is a string');

$other = BackupEnvelope::mint_tagged('chain-20261130_040000', $recipients);
btt_both_refuse($chain, $other['data_key'], 'the chain under another chain\'s key');
list($rc, $out) = btt_cli_chain($chain, $other['data_key'] . "\n");
$said = '';
try { BackupChain::verify_tags($chain, $other['data_key']); } catch (BackupTagException $e) { $said = $e->getMessage(); }
check(strpos($out, "not this chain's key") !== false && strpos($said, "not this chain's key") !== false,
	'and the refusal says it may be the wrong key, not only an altered manifest', $out . ' | ' . $said);

// The writer refuses what a reader would: nothing is tagged that could not be checked.
$refused = function (array $artifact) use ($mint) {
	try {
		BackupChain::add_run(BackupChain::start('chain-x', 'site', $mint['envelope'], '', BackupChain::VERSION), 0, 0, array('db' => $artifact), $mint['data_key']);
		return false;
	} catch (BackupChainException $e) {
		return true;
	}
};
check($refused(array('name' => 'db 0.sql.gz.enc', 'bytes' => 5, 'sha256' => str_repeat('a', 64)))
	&& $refused(array('name' => 'db-0000.sql.gz.enc', 'bytes' => 5, 'sha256' => ''))
	&& $refused(array('name' => 'db-0000.sql.gz.enc', 'bytes' => 0, 'sha256' => str_repeat('a', 64))),
	'add_run refuses to tag a name with whitespace, an empty hash or an empty size');

// What a tag does not do, pinned so nobody reads more into it: each run's
// manifest is a complete shorter chain, so runs cut off the END still verify.
$short = $alter(function (&$m) { array_pop($m['runs']); });
list($rc) = btt_cli_chain($short, $key . "\n");
check(BackupChain::verify_tags($short, $key) === true && $rc === 0, 'runs cut off the end still verify: that is an older genuine backup');

// ─────────────────────────────────────────────────────────────────────────────
section('A chain from before tags reads as it did');

$plain_mint = BackupEnvelope::mint('chain-20261101_040000', $recipients);
$old = BackupChain::start('chain-20261101_040000', 'site', $plain_mint['envelope'], 'no_chain', BackupChain::VERSION);
$old = BackupChain::add_run($old, 0, 0, array(
	'data' => btt_artifact('data-0000.tar.gz.enc', 10, 0), 'code' => btt_artifact('code-0000.tar.gz.enc', 10, 0),
	'db' => array('name' => 'db-0000.sql.gz.enc', 'bytes' => 10, 'sha256' => ''),
), $plain_mint['data_key']);
check(!isset($old['runs'][0]['tag']), 'a run added with an untagged key carries no tag');
list($rc, $out) = btt_cli_chain($old, $plain_mint['data_key'] . "\n");
check(BackupChain::verify_tags($old, $plain_mint['data_key']) === false && $rc === 0 && trim($out) === 'CHAIN_TAGS=none',
	'both say no tag is owed, an entry with an empty hash included', $out);

$old_manifest = $work . '/old-manifest.json';
file_put_contents($old_manifest, BackupChain::encode($old));
list($rc, $out, $wrote) = btt_open($old_manifest);
check($rc === 1 && !$wrote && strpos($out, '--manifest-sha256') !== false, 'open still wants its recorded hash, and writes no key without it', $out);
list($rc, $out, $wrote, $got) = btt_open($old_manifest, '--manifest-sha256 ' . hash_file('sha256', $old_manifest));
check($rc === 0 && $wrote && $got === $plain_mint['data_key'], 'and opens with it', $out);

// ─────────────────────────────────────────────────────────────────────────────
section('The shell tool opens a tagged chain on its tags alone');

$manifest_file = $work . '/manifest-0002.json';
file_put_contents($manifest_file, BackupChain::encode($chain));
list($rc, $out, $wrote, $got) = btt_open($manifest_file);
check($rc === 0 && $wrote && $got === $key, 'with no --manifest-sha256 and no --trust-bucket-manifest', $out);
list($rc, $out, $wrote) = btt_open($manifest_file, '--manifest-sha256 ' . str_repeat('0', 64));
check($rc === 1 && !$wrote, 'a --manifest-sha256 that is given is still enforced', $out);

$bad = $alter(function (&$m) { $m['runs'][1]['artifacts']['data']['bytes'] = 999; });
file_put_contents($manifest_file, BackupChain::encode($bad));
list($rc, $out, $wrote) = btt_open($manifest_file);
check($rc === 3 && !$wrote, 'an altered manifest exits 3 and no key is written', 'exit ' . $rc . ': ' . $out);
list($rc, $out, $wrote) = btt_open($manifest_file, '--trust-bucket-manifest');
check($rc === 3 && !$wrote, 'and --trust-bucket-manifest does not open it either', 'exit ' . $rc . ': ' . $out);
list($rc, $out, $wrote) = btt_open($manifest_file, '--manifest-sha256 ' . hash_file('sha256', $manifest_file));
check($rc === 3 && !$wrote, 'nor does the hash of the altered manifest', 'exit ' . $rc . ': ' . $out);

// The envelope replaced with another chain's: the key that opens is that chain's, and the tags are not its.
$swapped = $chain;
$swapped['envelope'] = $other['envelope'];
file_put_contents($manifest_file, BackupChain::encode($swapped));
list($rc, $out, $wrote) = btt_open($manifest_file);
check($rc === 3 && !$wrote, 'a chain whose envelope was replaced with another chain\'s is refused', 'exit ' . $rc . ': ' . $out);

// ─────────────────────────────────────────────────────────────────────────────
section('A standalone archive is checked against its sidecar');

$archive = $work . '/site-20261130_040000.tar.gz.enc';
$index   = $work . '/site-20261130_040000.objects.json.gz';
file_put_contents($archive, random_bytes(9000));
file_put_contents($index, gzencode('{"objects":[]}'));
$record = function ($path) { return array('name' => basename($path), 'bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)); };
$a_mint = BackupEnvelope::mint_tagged(basename($archive), $recipients);
$a_key  = $a_mint['data_key'];
$env    = BackupEnvelope::with_archive_tag($a_mint['envelope'], $a_key, $record($archive));
$sidecar = $archive . BackupEnvelope::SIDECAR_SUFFIX;
BackupEnvelope::write_sidecar($sidecar, $env);
$arg = function ($flag, $path) { return $flag . ' ' . escapeshellarg($path); };

/** Core's answer for an archive: true, false or 'refused'. */
$core = function (array $env, $key, $path, $index_path = null) {
	try {
		return BackupEnvelope::verify_archive_tag($env, $key, $path, $index_path);
	} catch (BackupTagException $e) {
		return 'refused';
	}
};
/** Both refuse this sidecar with these files, and the tool writes no key. */
$both_refuse = function (array $env, $what, $extra, $path, $index_path = null) use ($core, $a_key, $sidecar) {
	BackupEnvelope::write_sidecar($sidecar, $env);
	list($rc, $out, $wrote) = btt_open($sidecar, $extra);
	check($core($env, $a_key, $path, $index_path) === 'refused' && $rc === 3 && !$wrote, $what . ' is refused by both, and no key is written', 'exit ' . $rc . ': ' . $out);
};

check(isset($env['archive'], $env['tag']) && !isset($env['index']) && BackupEnvelope::decode(BackupEnvelope::encode($env))['tag'] === $env['tag'],
	'the sidecar records the archive and its tag');
list($rc, $out, $wrote, $got) = btt_open($sidecar, $arg('--archive', $archive));
check($core($env, $a_key, $archive) === true && $rc === 0 && $wrote && $got === $a_key, 'the archive it names opens in both', $out);
list($rc, $out, $wrote) = btt_open($sidecar);
check($rc === 3 && !$wrote && strpos($out, '--archive') !== false, 'the shell tool refuses a tagged sidecar without --archive, and says what to pass', $out);

$renamed = $work . '/renamed.enc';
copy($archive, $renamed);
list($rc) = btt_open($sidecar, $arg('--archive', $renamed));
check($core($env, $a_key, $renamed) === true && $rc === 0, 'the same bytes under another name on this disk are still the archive');

$changed = $work . '/changed.enc';
$bytes = (string)file_get_contents($archive);
$bytes[4000] = chr(ord($bytes[4000]) ^ 1);
file_put_contents($changed, $bytes);
$both_refuse($env, 'an archive with one bit changed', $arg('--archive', $changed), $changed);
file_put_contents($changed, substr($bytes, 0, 8000));
$both_refuse($env, 'a truncated archive', $arg('--archive', $changed), $changed);
$both_refuse($env, 'an archive that is not there', $arg('--archive', $work . '/missing.enc'), $work . '/missing.enc');

$e = $env; unset($e['tag']);
$both_refuse($e, 'a sidecar with its tag removed', $arg('--archive', $archive), $archive);
$e = $env; unset($e['archive']);
$both_refuse($e, 'a sidecar with its archive record removed', $arg('--archive', $archive), $archive);
$e = $env; $e['archive'] = $record($changed);
$both_refuse($e, 'a sidecar rewritten to describe another file', $arg('--archive', $changed), $changed);
$both_refuse($env, 'an index the run did not write', $arg('--archive', $archive) . ' ' . $arg('--index', $index), $archive, $index);

// With an offloaded-files index beside it.
$env_i = BackupEnvelope::with_archive_tag($a_mint['envelope'], $a_key, $record($archive), $record($index));
BackupEnvelope::write_sidecar($sidecar, $env_i);
check(strpos(BackupEnvelope::archive_statement($env_i['archive'], $env_i['index']), "\nindex " . basename($index) . ' ' . filesize($index) . ' ') !== false,
	'a run that wrote an index names it in the statement');
list($rc, $out, $wrote) = btt_open($sidecar, $arg('--archive', $archive) . ' ' . $arg('--index', $index));
check($core($env_i, $a_key, $archive, $index) === true && $rc === 0 && $wrote, 'the archive and its index open in both', $out);
list($rc) = btt_open($sidecar, $arg('--archive', $archive));
check($core($env_i, $a_key, $archive) === true && $rc === 0, 'the index is checked only when it is handed over');
$changed_index = $work . '/changed.objects.json.gz';
file_put_contents($changed_index, gzencode('{"objects":[{"name":"x"}]}'));
$both_refuse($env_i, 'a changed index', $arg('--archive', $archive) . ' ' . $arg('--index', $changed_index), $archive, $changed_index);
$e = $env_i; unset($e['index']);
$both_refuse($e, 'a sidecar with its index record removed', $arg('--archive', $archive), $archive);

// A sidecar from before tags: nothing is asked of it.
$u_mint = BackupEnvelope::mint(basename($archive), $recipients);
$u_env  = BackupEnvelope::with_archive_tag($u_mint['envelope'], $u_mint['data_key'], $record($archive));
check($u_env === $u_mint['envelope'], 'with_archive_tag leaves an untagged key\'s envelope as it came');
BackupEnvelope::write_sidecar($sidecar, $u_env);
list($rc, $out, $wrote, $got) = btt_open($sidecar);
check($core($u_env, $u_mint['data_key'], $archive) === false && $rc === 0 && $wrote && $got === $u_mint['data_key'],
	'a sidecar whose key owes no tag opens with no --archive, as it did', $out);
list($rc) = btt_open($sidecar, $arg('--archive', $changed));
check($rc === 0, 'and --archive is not consulted for it');

// ─────────────────────────────────────────────────────────────────────────────
section('restore_chain.sh checks the tags before it reads an archive');

// A chain directory whose files match the manifest, so the size and hash
// check passes and what is under test is the tags. --dry-run stops before the
// first decrypt, which is after everything this section is about.
$chain_dir = $work . '/chain';
@mkdir($chain_dir, 0700, true);
$objects_dir = $work . '/objects';
@mkdir($objects_dir, 0700, true);
$r_mint = BackupEnvelope::mint_tagged('chain-20261130_060000', $recipients);
$put = function ($name, $level = null) use ($chain_dir) {
	file_put_contents($chain_dir . '/' . $name, random_bytes(300));
	$a = array('name' => $name, 'bytes' => 300, 'sha256' => hash_file('sha256', $chain_dir . '/' . $name));
	if ($level !== null) { $a['level'] = $level; }
	return $a;
};
$build = function ($with_index) use ($put, $r_mint) {
	$m = BackupChain::start('chain-20261130_060000', 'site', $r_mint['envelope'], 'no_chain', BackupChain::VERSION);
	for ($seq = 0; $seq < 2; $seq++) {
		$n = str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
		$arts = array('data' => $put('data-' . $n . '.tar.gz.enc', $seq === 0 ? 0 : 1), 'code' => $put('code-' . $n . '.tar.gz.enc', $seq === 0 ? 0 : 1),
			'db' => $put('db-' . $n . '.sql.gz.enc'));
		if ($with_index) { $arts['objects'] = $put('objects-' . $n . '.json.gz'); }
		$m = BackupChain::add_run($m, $seq, 0, $arts, $r_mint['data_key']);
	}
	return $m;
};
$chain_key = $work . '/chain.key';
file_put_contents($chain_key, $r_mint['data_key'] . "\n");
$restore = function ($manifest, $extra = '', $script = null) use ($tools, $chain_dir, $chain_key) {
	foreach (glob($chain_dir . '/manifest*.json') ?: array() as $f) { @unlink($f); }
	file_put_contents($chain_dir . '/manifest-0001.json', BackupChain::encode($manifest));
	return btt_run('bash ' . escapeshellarg($script ?: $tools . '/restore_chain.sh') . ' site --artifacts ' . escapeshellarg($chain_dir)
		. ' --key-file ' . escapeshellarg($chain_key) . ' --dry-run ' . $extra);
};

$good = $build(true);
list($rc, $out) = $restore($good);
check($rc === 0 && strpos($out, 'Chain tags: verified') !== false && strpos($out, 'RESTORE_PLAN_OK') !== false, 'a tagged chain plans, saying its tags verified', $out);
check(strpos($out, 'nothing vouches for it') === false, 'and is not told that nothing vouches for its manifest');
list($rc, $out) = $restore($good, '--objects ' . escapeshellarg($objects_dir));
check($rc === 0 && strpos($out, 'RESTORE_PLAN_OK') !== false, 'with its offloaded-files index as the run wrote it, it plans', $out);

// The manifest and the archive changed together, so the plain hash check passes: only the tag catches it.
$forged = $good;
file_put_contents($chain_dir . '/data-0001.tar.gz.enc', random_bytes(300));
$forged['runs'][1]['artifacts']['data']['sha256'] = hash_file('sha256', $chain_dir . '/data-0001.tar.gz.enc');
list($rc, $out) = $restore($forged);
check($rc !== 0 && strpos($out, 'tamper tag') !== false && strpos($out, 'RESTORE_PLAN_OK') === false,
	'an archive replaced together with its entry in the manifest stops the restore', $out);
$no_hash = $good;
$no_hash['runs'][1]['artifacts']['db']['sha256'] = '';
list($rc, $out) = $restore($no_hash);
check($rc !== 0 && strpos($out, 'RESTORE_PLAN_OK') === false, 'an entry with an empty hash stops it too', $out);

$good = $build(true);
file_put_contents($chain_dir . '/objects-0001.json.gz', random_bytes(300));
list($rc, $out) = $restore($good, '--objects ' . escapeshellarg($objects_dir));
check($rc !== 0 && strpos($out, 'not the offloaded-files index run 1 wrote') !== false, 'a changed offloaded-files index is refused', $out);
@unlink($chain_dir . '/objects-0001.json.gz');
list($rc, $out) = $restore($good, '--objects ' . escapeshellarg($objects_dir));
check($rc !== 0 && strpos($out, 'that is not here') !== false, 'a missing one is refused, not skipped with a warning', $out);
list($rc, $out) = $restore($good);
check($rc === 0, 'and neither matters to a restore that brings no offloaded files home', $out);
@unlink($chain_dir . '/objects-0000.json.gz');
$bare = $build(false);
file_put_contents($chain_dir . '/objects-0001.json.gz', random_bytes(300));
list($rc, $out) = $restore($bare, '--objects ' . escapeshellarg($objects_dir));
check($rc !== 0 && strpos($out, 'wrote no offloaded-files index') !== false, 'an index the run did not write is refused', $out);
@unlink($chain_dir . '/objects-0001.json.gz');

// A chain from before tags restores as it did, the missing index a warning's business.
$p_mint = BackupEnvelope::mint('chain-20261101_060000', $recipients);
file_put_contents($chain_key, $p_mint['data_key'] . "\n");
$plain_chain = BackupChain::start('chain-20261101_060000', 'site', $p_mint['envelope'], 'no_chain', BackupChain::VERSION);
$plain_chain = BackupChain::add_run($plain_chain, 0, 0, array('data' => $put('data-0000.tar.gz.enc', 0), 'code' => $put('code-0000.tar.gz.enc', 0),
	'db' => array('name' => 'db-0000.sql.gz.enc', 'bytes' => 300, 'sha256' => '')), $p_mint['data_key']);
list($rc, $out) = $restore($plain_chain, '--objects ' . escapeshellarg($objects_dir));
check($rc === 0 && strpos($out, 'Chain tags: none (a backup from before tags)') !== false && strpos($out, 'nothing vouches for it') !== false,
	'an untagged chain plans as before, an empty hash and no index included, and is told nothing vouches for it', $out);

// An untagged key owes no tag, so it needs neither the tool nor php to say so.
$alone = $work . '/alone';
@mkdir($alone, 0700, true);
copy($tools . '/restore_chain.sh', $alone . '/restore_chain.sh');
list($rc, $out) = $restore($plain_chain, '', $alone . '/restore_chain.sh');
check($rc === 0 && strpos($out, 'Chain tags: none') !== false && strpos($out, 'RESTORE_PLAN_OK') !== false,
	'an untagged chain plans with no envelope tool beside the script', $out);

// Fails closed: no tool, or one too old to know the verb, and nothing is restored.
file_put_contents($chain_key, $r_mint['data_key'] . "\n");
$good = $build(false);
list($rc, $out) = $restore($good, '', $alone . '/restore_chain.sh');
check($rc !== 0 && strpos($out, 'backup_envelope.php is not beside this script') !== false && strpos($out, 'RESTORE_PLAN_OK') === false,
	'with no envelope tool beside it, the restore stops', $out);
file_put_contents($alone . '/backup_envelope.php', "<?php\nfwrite(STDERR, \"Usage:\\n\");\nexit(1);\n");
list($rc, $out) = $restore($good, '', $alone . '/restore_chain.sh');
check($rc !== 0 && strpos($out, 'RESTORE_PLAN_OK') === false, 'with a tool too old to check tags, the restore stops', $out);
file_put_contents($alone . '/backup_envelope.php', "<?php\nfwrite(STDOUT, \"CHAIN_TAGS=none\\n\");\nexit(0);\n");
list($rc, $out) = $restore($good, '', $alone . '/restore_chain.sh');
check($rc !== 0 && strpos($out, 'RESTORE_PLAN_OK') === false, 'a tagged key is never answered with "none"', $out);
file_put_contents($alone . '/backup_envelope.php', "<?php\nfwrite(STDERR, \"Deprecated: something\\n\");\nfwrite(STDOUT, \"CHAIN_TAGS=verified\\n\");\nexit(0);\n");
list($rc, $out) = $restore($good, '', $alone . '/restore_chain.sh');
check($rc === 0 && strpos($out, 'Chain tags: verified') !== false, 'what the tool prints on stderr is not read as its answer', $out);

// ─────────────────────────────────────────────────────────────────────────────
section('The verifier and staging check the tags');

$v_dir = $work . '/verify';
@mkdir($v_dir, 0700, true);
file_put_contents($chain_key, $r_mint['data_key']);
$tampered = $good;
$tampered['runs'][1]['artifacts']['data']['bytes'] = 301;
$result = BackupVerifier::read_all($v_dir, $tampered, null, $chain_key);
check(($result['result'] ?? '') === BackupVerifier::RESULT_FAIL && strpos((string)($result['reason'] ?? ''), 'tamper tag') !== false,
	'read_all fails a chain whose tag is wrong, before it reads an artifact', json_encode($result));
$result = BackupVerifier::read_all($v_dir, $good, null, $chain_key);
check(strpos((string)($result['reason'] ?? ''), 'tamper tag') === false && strpos((string)($result['reason'] ?? ''), 'Missing backup artifact') !== false,
	'and gets past the tags to the artifacts for one whose tags are right', json_encode($result));

// ─────────────────────────────────────────────────────────────────────────────
section('The restore engines stop on a refused tag');

// restore_database.sh run from a copy of the tools, so the machine key it
// reads is one this test made. It never reaches a database: the tag is
// refused while the key is being resolved, and a standing key is not tried.
$box = $work . '/box';
@mkdir($box . '/maintenance_scripts/sysadmin_tools', 0700, true);
@mkdir($box . '/public_html/includes', 0700, true);
@mkdir($box . '/config', 0700, true);
foreach (array('restore_database.sh', 'backup_envelope.php') as $f) { copy($tools . '/' . $f, $box . '/maintenance_scripts/sysadmin_tools/' . $f); }
foreach (array('MlKem768.php', 'XWing.php', 'SealedBox.php') as $f) { copy(PathHelper::getIncludePath('includes/' . $f), $box . '/public_html/includes/' . $f); }
file_put_contents($box . '/config/backup_site_key', base64_encode($site));
$dump = $work . '/nodb-20261130_040000.sql.gz.enc';
file_put_contents($dump, 'Salted__' . random_bytes(500));
$d_mint = BackupEnvelope::mint_tagged(basename($dump), $recipients);
BackupEnvelope::write_sidecar($dump . BackupEnvelope::SIDECAR_SUFFIX, BackupEnvelope::with_archive_tag($d_mint['envelope'], $d_mint['data_key'], $record($dump)));
file_put_contents($dump, 'Salted__' . random_bytes(500));
list($rc, $out) = btt_run('BACKUP_ENCRYPTION_KEY=standing-key bash ' . escapeshellarg($box . '/maintenance_scripts/sysadmin_tools/restore_database.sh')
	. ' jy_tamper_tags_no_such_db ' . escapeshellarg($dump) . ' --non-interactive');
check($rc === 5 && strpos($out, 'does not match its tamper tag') !== false && strpos($out, 'ARCHIVE_CORRUPT') !== false,
	'restore_database.sh stops on a replaced dump, saying so', 'exit ' . $rc . ': ' . $out);
check(strpos($out, 'Decryption failed') === false && strpos($out, 'DECRYPT_FAILED') === false,
	'and does not go on to try the standing key', $out);

$project_sh = (string)file_get_contents($tools . '/restore_project.sh');
check(strpos($project_sh, '--archive "$archive_path" --key-out "$unsealed"') !== false
	&& preg_match('/if \[ "\$open_rc" -eq 3 \]; then.*?exit 1/s', $project_sh) === 1,
	'restore_project.sh hands the archive to open and stops on the tag-refused exit');

harness_finish();
