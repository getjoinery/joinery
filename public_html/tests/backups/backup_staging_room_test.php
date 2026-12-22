<?php
/** @joinery-test
 * name: backup_staging_room
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [includes/BackupStaging.php, includes/BackupFetch.php, utils/verify_backup.php]
 */
/**
 * A disk that fills partway through a set (BackupStaging::fetch_artifacts).
 *
 * The files fetched so far are removed with the workspace, so the refusal has
 * to say what was needed and free before the set was fetched. Said as measured
 * at the file that did not fit, a person sees more room than the message asks
 * for, and every later verify says the same thing.
 *
 * The upload ledger is a stand-in: the real one is root's record of this
 * machine's own backups, and a test must not write to it.
 *
 * Run: php tests/backups/backup_staging_room_test.php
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
		public static function lookup($profile, $relname) { return self::$entries[$relname] ?? null; }
		public static function verify($profile, $relname, $path) { return array('ok' => true, 'reason' => ''); }
	}
}

// Each file asks for its includes by path, which would load the real ledger
// over the stand-in. Every class here resolves by name, so the source runs
// with those lines taken out.
foreach (array('BackupFetch', 'BackupObjects', 'BackupStaging') as $class) {
	$source = (string)file_get_contents(PathHelper::getIncludePath('includes/' . $class . '.php'));
	eval('?>' . preg_replace('#^require_once.*$#m', '', $source));
}

$chain = 'chain-20260901_040000';
$work  = harness_scratch_dir('backup_staging_room');
$first = 40000000;

BackupFetch::$attempt_hook = function ($url, $sink, $max) use ($first) {
	file_put_contents($sink, str_repeat('x', $first));
	return array('ok' => true, 'error' => '');
};
harness_defer(function () { BackupFetch::$attempt_hook = null; });

/**
 * Ask for a set, and hand back the numbers of its refusal (null when it was
 * not for want of disk), with the free space read just before the last file
 * was measured: other suites use this disk at the same time.
 */
$short_of = function (array $sizes) use ($chain, $work) {
	$free = 0;
	$progress = function ($what, $name) use (&$free, $work) {
		clearstatcache();
		$free = (int)disk_free_space($work);
	};
	BackupLedger::$entries = array();
	$links = array();
	foreach ($sizes as $name => $bytes) {
		BackupLedger::$entries[$chain . '/' . $name] = array('bytes' => $bytes, 'sha256' => 'x');
		$links[$name] = 'https://x.invalid/' . $name;
	}
	try {
		BackupStaging::fetch_artifacts('site', $work, $chain, array_keys($sizes), $links, 0, $progress);
	} catch (BackupStagingException $e) {
		return array('short' => $e->short, 'free' => $free, 'message' => $e->getMessage());
	}
	return array('short' => null, 'free' => $free, 'message' => 'no refusal');
};
$near = function ($a, $b) { return abs($a - $b) < 20000000; };

section('A file that does not fit is refused with both numbers');
$huge = (int)disk_free_space($work);
$headroom = (int)($huge * 0.25);
$got = $short_of(array('only.enc' => $huge));
check(is_array($got['short']) && $got['short']['needs_bytes'] === $huge + $headroom, 'needs the file and its headroom', json_encode($got));
check(is_array($got['short']) && $near($got['short']['free_bytes'], $got['free']), 'and says what is free', json_encode($got));

section('Refused on the second file, the numbers are those before the first was fetched');
$got = $short_of(array('a.enc' => $first, 'b.enc' => $huge));
check(is_file($work . '/a.enc') && filesize($work . '/a.enc') === $first, 'the first file was fetched');
check(is_array($got['short']) && $got['short']['needs_bytes'] === $first + $huge + $headroom,
	'needs counts the first file too', json_encode($got));
check(is_array($got['short']) && $near($got['short']['free_bytes'], $got['free'] + $first),
	'and free counts the room the first file took', json_encode($got));

harness_finish();
