<?php
/** @joinery-test
 * name: backup_runner
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The self-backup runner.
 *
 * Two things here can destroy data and one can produce a worthless backup, so
 * those are what is asserted:
 *
 *   * retention decides which restore points to delete — it must never empty
 *     backup storage, whatever it is asked for
 *   * the local sweep deletes files by age — it must not take the envelope off
 *     an archive it is keeping, and 0 must mean never
 *   * the local sweep must reach inside chain directories, and must leave the
 *     manifest and snapshot alone: nothing else deletes a chain artifact on a
 *     managed node, and losing either file silently forces a full every run
 *   * the run must ship the archive IT made, not whatever happens to look
 *     newest in the directory
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/BackupRunner.php'));
require_once(PathHelper::getIncludePath('includes/BackupEnvelope.php'));

// ── Retention selection ─────────────────────────────────────────────────────
section('Retention keeps days of history and never empties backup storage');

$now = gmmktime(12, 0, 0, 9, 23, 2026);
$day = 86400;
// Newest first: points started 0, 1, 2, 9, 20, 30, 40 days ago.
$pts = array();
foreach (array('d0' => 0, 'd1' => 1, 'd2' => 2, 'd9' => 9, 'd20' => 20, 'd30' => 30, 'd40' => 40) as $name => $ago) {
	$pts[] = array('item' => $name, 'time' => $now - $ago * $day);
}

$s = BackupRunner::surplus($pts, 28, $now);
check($s === array('d40'),
	'28 days keeps everything inside the window and d30, which a restore to day 28 starts from',
	implode(',', $s));
$s = BackupRunner::surplus($pts, 5, $now);
check($s === array('d20', 'd30', 'd40'),
	'5 days keeps d0-d2 and d9, the point covering the window start', implode(',', $s));
check(BackupRunner::surplus($pts, 100, $now) === array(),
	'a window longer than the history drops nothing');
check(BackupRunner::surplus(array(), 28, $now) === array(),
	'an empty backup storage has nothing surplus');
check(BackupRunner::surplus(array(array('item' => 'only', 'time' => $now - 400 * $day)), 1, $now) === array(),
	'a single backup is never surplus, however old');

// Daily fulls from code-tree swaps: a count would keep days; the window keeps a month.
$daily = array();
for ($i = 0; $i < 40; $i++) { $daily[] = array('item' => 'c' . $i, 'time' => $now - $i * $day); }
$s = BackupRunner::surplus($daily, 28, $now);
check(count($s) === 10 && $s[0] === 'c30',
	'a new chain every day keeps days 0-28 and day 29, which covers the window start', count($s) . ' surplus, first ' . ($s[0] ?? ''));

// A stale history: nothing inside the window. The newest is kept and also covers the window.
$stale = array(
	array('item' => 'old1', 'time' => $now - 50 * $day),
	array('item' => 'old2', 'time' => $now - 60 * $day),
	array('item' => 'old3', 'time' => $now - 70 * $day),
);
check(BackupRunner::surplus($stale, 7, $now) === array('old2', 'old3'),
	'with nothing recent, the newest is kept: it is the point the whole window restores from',
	implode(',', BackupRunner::surplus($stale, 7, $now)));

// A misconfigured or corrupted window must not be read as "delete everything".
foreach (array(0, -1, -100, '0', 'nonsense') as $bad) {
	$s = BackupRunner::surplus($pts, $bad, $now);
	check(!in_array('d0', $s, true),
		'a window of ' . var_export($bad, true) . ' never drops the newest', implode(',', $s));
	check(count($s) <= count($pts) - 1, 'and keeps at least one');
}

// ── Local sweep ─────────────────────────────────────────────────────────────
section('Local sweep');

// The run's own scratch, removed whole when the run ends (however it ends).
$work = harness_scratch_dir('backup_runner');

$make = function ($name, $age_days) use ($work) {
	$path = $work . '/' . $name;
	file_put_contents($path, 'x');
	touch($path, time() - (int)($age_days * 86400));
	return $path;
};

$old_archive  = $make('site-old.tar.gz.enc', 30);
$old_sidecar  = $make('site-old.tar.gz.enc' . BackupEnvelope::SIDECAR_SUFFIX, 30);
$new_archive  = $make('site-new.tar.gz.enc', 1);
$new_sidecar  = $make('site-new.tar.gz.enc' . BackupEnvelope::SIDECAR_SUFFIX, 1);
$old_snapshot = $make('auto_pre_restore_20260101.sql.gz', 30);
$unrelated    = $make('notes.txt', 90);


// The sweep takes a backup file only once a run of its kind has finished
// off-site after it (F2): one did, two days ago.
$sweep_upload = function ($slug, $profile, $chain_id = null) {
	$h = new BackupHistory(NULL);
	if ($chain_id !== null) { $h->set('bkh_chain_id', $chain_id); $h->set('bkh_chain_seq', 0); }
	$h->set('bkh_type', 'project');
	$h->set('bkh_outcome', 'success');
	$h->set('bkh_slug', $slug);
	$h->set('bkh_profile', $profile);
	$h->set('bkh_destination', 'target');
	$h->set('bkh_start_time', gmdate('Y-m-d H:i:s', time() - 2 * 86400 - 600));
	$h->set('bkh_upload_time', gmdate('Y-m-d H:i:s', time() - 2 * 86400));
	$h->save();
	harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $h->key);
};
$sweep_slug = 'runner-sweep-' . getmypid();
$sweep_upload($sweep_slug, 'site');
$sweep_upload($sweep_slug, 'site', BackupChain::DIR_PREFIX . '20260101_030000');
$plan = array('output_dir' => $work, 'keep_local' => 7, 'slug' => $sweep_slug, 'profile' => 'site');
$swept = BackupRunner::sweep_local($plan);

check(!file_exists($old_archive), 'an archive past the window is swept');
check(!file_exists($old_sidecar), 'and its envelope goes with it, never left orphaned');
check(!file_exists($old_snapshot), 'the auto_pre_* snapshot a restore left behind is swept too');
check(file_exists($new_archive), 'a recent archive is kept');
check(file_exists($new_sidecar), 'and keeps its envelope — sweeping it would strand the archive');
check(file_exists($unrelated), 'a file that is not a backup is left alone');
check($swept >= 2, 'the sweep reports what it removed', (string)$swept);

// 0 means never, not "immediately".
$keep_all = $make('site-ancient.tar.gz.enc', 400);
$none = BackupRunner::sweep_local(array('output_dir' => $work, 'keep_local' => 0));
check($none === 0 && file_exists($keep_all),
	'a window of 0 sweeps nothing at all, however old the file');

// ── Chain directories ───────────────────────────────────────────────────────
// Incremental runs write one directory down, where the single-level glob above
// never sees them. On a managed node nothing else deletes a local chain
// artifact either — enforce_chain_retention() is gated on pruning the bucket,
// which such a node deliberately does not do — so a miss here means those
// archives are kept forever while the sweep reports success.
section('Local sweep reaches inside a chain');

// The ancient file the previous case parked at the top level would be swept by
// this pass too, and the count below is meant to be about the chain alone.
@unlink($keep_all);

$chain_d = $work . '/' . BackupChain::DIR_PREFIX . '20260101_030000';
@mkdir($chain_d, 0700, true);

$make_in = function ($name, $age_days) use ($chain_d) {
	$path = $chain_d . '/' . $name;
	file_put_contents($path, 'x');
	touch($path, time() - (int)($age_days * 86400));
	return $path;
};

$chain_old_files = $make_in('files-0000.tar.gz.enc', 30);
$chain_old_db    = $make_in('db-0000.sql.gz.enc', 30);
$chain_old_meta  = $make_in('meta-0000.tar.gz.enc', 30);
$chain_new_files = $make_in('files-0009.tar.gz.enc', 1);
$chain_manifest  = $make_in(BackupChain::MANIFEST_NAME, 30);
$chain_snapshot  = $make('.site.snar', 30);

$swept_chain = BackupRunner::sweep_local(array('output_dir' => $work, 'keep_local' => 7, 'slug' => $sweep_slug, 'profile' => 'site'));

check(!file_exists($chain_old_files), 'a chain archive past the window is swept');
check(!file_exists($chain_old_db) && !file_exists($chain_old_meta),
	'every artifact kind goes, not just the files tar');
check(file_exists($chain_new_files),
	'a recent run in the same chain is kept — the window is per file, not per chain');
check(file_exists($chain_manifest),
	'the manifest survives: without it the next run reads no_chain and starts a fresh full');
check(file_exists($chain_snapshot),
	'the snapshot survives: without it the next run reads snar_lost and starts a fresh full');
check(is_dir($chain_d),
	'the emptied chain directory stays — retiring a chain is chain retention\'s call');
check($swept_chain === 3, 'the sweep counts what it removed from the chain', (string)$swept_chain);

// ── Plan refusals ───────────────────────────────────────────────────────────
section('The run refuses rather than producing something worthless');

// slug() is what a retention delete prefixes with, so it must reject anything
// that could widen a delete past this site.
$settings_row = function ($name, $value) {
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare(
		"INSERT INTO stg_settings (stg_name, stg_value, stg_usr_user_id, stg_create_time, stg_update_time, stg_group_name)
		 VALUES (?, ?, 1, NOW(), NOW(), 'backups')
		 ON CONFLICT (stg_name) DO UPDATE SET stg_value = EXCLUDED.stg_value");
	$q->execute(array($name, $value));
};

$db = DbConnector::get_instance()->get_db_link();
$q = $db->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
$q->execute(array('backup_path_slug'));
$original_slug = (string)$q->fetchColumn();

foreach (array('../other-site', 'a/b', 'has space', 'semi;colon', '*') as $bad) {
	$settings_row('backup_path_slug', $bad);
	$threw = false;
	try { BackupRunner::slug(); } catch (Exception $e) { $threw = true; }
	check($threw, 'a backup folder name of ' . var_export($bad, true) . ' is refused');
}

$settings_row('backup_path_slug', 'good-name_1');
check(BackupRunner::slug() === 'good-name_1', 'a sane folder name is accepted', BackupRunner::slug());

$settings_row('backup_path_slug', $original_slug);

// A run with nothing configured reports why instead of failing obscurely —
// and does NOTHING else. This check once called run(array()) as-is, on a box
// where backups ARE configured: it passed only because a REAL full-site
// backup (30s of tar+encrypt, every gate run) happened to fail afterwards —
// a crash read as a refusal — leaving an empty chain directory and a failed
// history row each time (159 dirs and 198 rows stood on dev when noticed).
// So: make the site genuinely unconfigured for this one call, and pin the
// shelf and the history untouched.
$q = $db->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
$q->execute(array('backup_target_id'));
$original_target = $q->fetchColumn();
$settings_row('backup_target_id', '');

$shelf = PathHelper::getSiteRoot() . '/backups';
$shelf_before = is_dir($shelf) ? scandir($shelf) : array();
$hist_before = (int)$db->query('SELECT count(*) FROM bkh_backup_history')->fetchColumn();

$run_started = microtime(true);
$result = BackupRunner::run(array());
$run_ms = (int)round((microtime(true) - $run_started) * 1000);

// Restore before asserting, so a failed check cannot strand the setting.
if ($original_target === false) {
	$db->exec("DELETE FROM stg_settings WHERE stg_name = 'backup_target_id'");
} else {
	$settings_row('backup_target_id', $original_target);
}

check($result['status'] === 'skipped',
	'an unconfigured site is SKIPPED — a crash after doing work is not a refusal', $result['status']);
check(stripos($result['message'], 'target') !== false, 'and says what is missing', $result['message']);
check($run_ms < 2000, 'refusing costs nothing', $run_ms . 'ms');
$shelf_after = is_dir($shelf) ? scandir($shelf) : array();
check($shelf_after === $shelf_before, 'backup storage is untouched — no chain directory was created');
$hist_after = (int)$db->query('SELECT count(*) FROM bkh_backup_history')->fetchColumn();
check($hist_after === $hist_before, 'and no history row was written');

// A chosen target that is disabled is named, not reported as "none configured".
$disabled_target = new BackupTarget(NULL);
$disabled_target->set('bkt_name', harness_fixture_name('disabled target'));
$disabled_target->set('bkt_provider', 's3');
$disabled_target->set('bkt_bucket', 'harnesstest-disabled');
$disabled_target->set('bkt_credentials', array('access_key' => 'k', 'secret_key' => 's', 'region' => 'us-east-1', 'endpoint' => 'https://s3.us-east-1.amazonaws.com'));
$disabled_target->set('bkt_enabled', false);
$disabled_target->prepare();
$disabled_target->save();
harness_defer(function () use ($disabled_target) { $disabled_target->permanent_delete(); });
$settings_row('backup_target_id', (string)(int)$disabled_target->key);
$result = BackupRunner::run(array());
if ($original_target === false) {
	$db->exec("DELETE FROM stg_settings WHERE stg_name = 'backup_target_id'");
} else {
	$settings_row('backup_target_id', $original_target);
}
check($result['status'] === 'skipped', 'a disabled chosen target is SKIPPED', $result['status']);
check(strpos($result['message'], harness_fixture_name('disabled target')) !== false && strpos($result['message'], 'disabled') !== false,
	'and the refusal names the target and says it is disabled', $result['message']);

// ── One start time ──────────────────────────────────────────────────────────
section('A run reports the start time its history row holds');

// A management node's run the broker turns away: the row is made, nothing is
// built, and the result still says when the run began, by the row.
$started_slug = 'runner-started-' . getmypid();
BackupBroker::$transport_for_tests = function () { return array('status' => 409, 'error' => 'this run is over'); };
harness_defer(function () { BackupBroker::$transport_for_tests = null; });
$refused = BackupRunner::run(array('profile' => 'manager', 'manager' => array('bucket' => 'bkt', 'slug' => $started_slug,
	'credentials' => array('broker' => 'https://broker.invalid/api/v1/broker', 'run_id' => 1, 'token' => str_repeat('a', 64)))));
BackupBroker::$transport_for_tests = null;
if ($refused['status'] === 'skipped') {
	harness_skip('the reported start time', $refused['message']);
} else {
	$q = $db->prepare('SELECT bkh_backup_history_id, bkh_start_time, bkh_outcome FROM bkh_backup_history WHERE bkh_slug = ?');
	$q->execute(array($started_slug));
	$made = $q->fetchAll(PDO::FETCH_ASSOC);
	foreach ($made as $m) { harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $m['bkh_backup_history_id']); }
	check($refused['status'] === 'error' && count($made) === 1 && $made[0]['bkh_outcome'] === 'failed', 'the refused run is recorded', json_encode($refused));
	check(($refused['started'] ?? '') === substr((string)$made[0]['bkh_start_time'], 0, 19), 'and its result carries that row\'s start time',
		json_encode($refused) . ' ' . $made[0]['bkh_start_time']);
}
check(preg_match('/BACKUP_TIME=\' \. \(\$result\[\'started\'\] \?\? /', (string)file_get_contents(PathHelper::getIncludePath('utils/run_backup.php'))) === 1,
	'which is the time run_backup.php prints for a management node');

// ── What clean-ups have not finished, for a management node ─────────────────
$script = (string)file_get_contents(PathHelper::getIncludePath('utils/run_backup.php'));
$from = strpos($script, '// What the clean-up after these runs');
$to = strpos($script, '// How many days of backups', (int)$from);
check($from !== false && $to !== false, 'run_backup.php says it after a run\'s own figures');
$prints = function (string $profile, string $status) use ($script, $from, $to): string {
	$result = array('status' => $status);
	ob_start();
	eval(substr($script, $from, $to - $from));
	return (string)ob_get_clean();
};
BackupCleanup::$base_for_tests = harness_scratch_dir('run_backup_cleanup');
$its_dir = BackupProfile::output_dir('manager', BackupCleanup::$base_for_tests);
@mkdir($its_dir, 0700, true);
$first = time() - 4 * 86400;
BackupCleanup::note($its_dir, array('files on this server' => "could not\ndelete /x"), $first);
$once = $prints('manager', 'success');
BackupCleanup::note($its_dir, array('files on this server' => 'could not delete /x'));
$line = $prints('manager', 'success');
$verdict = class_exists('JobResultProcessor') ? JobResultProcessor::parse_backup_run_verdict("BACKUP_RESULT=success\n" . $line, 'completed') : null;
check($once === '' && $line === 'BACKUP_CLEANUP_PROBLEM=files on this server, since ' . gmdate('Y-m-d H:i', $first) . " UTC (could not delete /x)\n",
	'a clean-up failing for days is one line of a good run, and one night is none', json_encode(array($once, $line)));
check($prints('manager', 'error') === '' && $prints('site', 'success') === '', 'a failed run and the other profile\'s say nothing of it');
if ($verdict !== null) {
	check($verdict['status'] === 'success' && $verdict['warning'] === '' && strpos((string)$verdict['cleanup'], 'files on this server, since ') === 0,
		'and a management node reads it as a good run with something to say', json_encode($verdict));
}
BackupCleanup::$base_for_tests = null;

// ── A run that cannot be written down ───────────────────────────────────────
section('A run whose first record cannot be made ends as a failed run, not as an error thrown');

// A name no history row can hold: neither the row nor its failure is saved.
$long_slug = str_repeat('l', 300);
$told = array();
BackupBroker::$transport_for_tests = function ($action, $body) use (&$told) { $told[] = $action . ':' . ($body['cause'] ?? ''); return array('data' => array()); };
$threw = '';
try {
	$lost = BackupRunner::run(array('profile' => 'manager', 'manager' => array('bucket' => 'bkt', 'slug' => $long_slug,
		'credentials' => array('broker' => 'https://broker.invalid/api/v1/broker', 'run_id' => 1, 'token' => str_repeat('b', 64)))));
} catch (\Throwable $e) {
	$threw = get_class($e) . ': ' . $e->getMessage();
	$lost = array('status' => 'threw', 'message' => '');
}
BackupBroker::$transport_for_tests = null;
if ($lost['status'] === 'skipped') {
	harness_skip('the first record', $lost['message']);
} else {
	check($lost['status'] === 'error' && strpos($lost['message'], 'Backup failed: ') === 0, 'it is reported as a failed backup', $threw . json_encode($lost));
	check(count($told) === 1 && strpos($told[0], 'abort:') === 0 && strlen($told[0]) > 6, 'and the management node\'s broker is told why', json_encode($told));
	$base = BackupRunner::output_dir();
	$again = BackupRunner::take_locks(array('base_dir' => $base, 'output_dir' => BackupProfile::output_dir(BackupProfile::MANAGER, $base)));
	check(is_array($again), 'the machine is free for the next backup');
	BackupRunner::release_locks($again);
}
$threw = '';
try { $lost = BackupRunner::run(array('profile' => 'nobody')); } catch (\Throwable $e) { $threw = $e->getMessage(); $lost = array('status' => 'threw', 'message' => ''); }
check($lost['status'] === 'error' && strpos($lost['message'], 'Backup failed: ') === 0, 'nor does a run that cannot be planned throw', $threw . json_encode($lost));

// ── A machine already at work ───────────────────────────────────────────────
section('A backup that finds another at work waits for it');

// The locks are a scratch directory's, held by this process on another handle:
// flock refuses a second handle whoever holds the first.
$busy_plan = array('profile' => 'site', 'base_dir' => $work . '/busy', 'output_dir' => $work . '/busy/site');
@mkdir($busy_plan['output_dir'], 0700, true);
foreach (array('another profile or a verification' => BackupProfile::machine_lock_path($busy_plan['base_dir']),
		'a run of the same profile' => $busy_plan['output_dir'] . '/.jy_backup.lock') as $whose => $path) {
	$other = fopen($path, 'c');
	check(flock($other, LOCK_EX | LOCK_NB), 'the lock of ' . $whose . ' is held');
	check(BackupRunner::take_locks($busy_plan) === false, 'a backup does not start beside ' . $whose);
	flock($other, LOCK_UN);
	fclose($other);
}
$free = BackupRunner::take_locks($busy_plan);
check(is_array($free), 'and starts once both are free');
BackupRunner::release_locks($free);

$busy = BackupRunner::busy_result();
check($busy['status'] === 'skipped' && $busy['busy'] === true && strpos($busy['message'], 'has not started') !== false,
	'it says it has not started, and that this was a busy machine', json_encode($busy));
require_once(PathHelper::getIncludePath('tasks/BackupRun.php'));
check(BackupRun::task_result($busy)['status'] === 'retry' && BackupRun::task_result($busy)['message'] === $busy['message'],
	'the scheduled task answers retry, so the day is not counted as backed up');
check(BackupRun::task_result(array('status' => 'skipped', 'message' => 'No backup target is configured'))['status'] === 'skipped'
	&& BackupRun::task_result(array('status' => 'error', 'message' => 'x'))['status'] === 'error',
	'not set up stays skipped, and a failure stays a failure');
$run_source = substr($runner_source = file_get_contents(PathHelper::getIncludePath('includes/BackupRunner.php')),
	strpos($runner_source, 'public static function run('), 3000);
check(preg_match('/take_locks\(\$plan\);\s*if \(\$locks === false\) \{\s*return self::busy_result\(\);/', $run_source) === 1,
	'a run takes its locks there and answers busy when it cannot');

// ── Staged chain restores nobody came back for ──────────────────────────────
section('A staged chain restore is swept as a unit');

// stage_chain downloads a whole chain onto the node and recovers the chain data
// key beside it, so an operator can approve a restore against artifacts already
// verified there. Deciding NOT to approve is an ordinary outcome — and nothing
// removed the workspace afterwards, so a look at an approval screen left the
// entire chain on disk for ever. Measured at 67MB for a small site.
$base = $work . '/base';
$profile_out = $base . '/manager';
@mkdir($profile_out, 0700, true);

$staged = $base . '/' . BackupRunner::STAGED_RESTORE_PREFIX . BackupChain::DIR_PREFIX . '20260101_040000';
@mkdir($staged, 0700, true);
file_put_contents($staged . '/files-0000.tar.gz.enc', 'x');
file_put_contents($staged . '/' . BackupChain::MANIFEST_NAME, '{}');
// The recovered chain data key. BackupNaming does not know this name, so a
// sweep that folded the workspace's files into the ordinary candidate list
// would delete the archives and leave the KEY — the worse half of the leak.
file_put_contents($staged . '/chain.key', 'a-recovered-data-key');
touch($staged, time() - (30 * 86400));

$fresh = $base . '/' . BackupRunner::STAGED_RESTORE_PREFIX . BackupChain::DIR_PREFIX . '20260101_050000';
@mkdir($fresh, 0700, true);
file_put_contents($fresh . '/files-0000.tar.gz.enc', 'x');

// A manager-profile plan: output_dir is a level BELOW the base, which is why
// the workspace has to be resolved from base_dir and not from output_dir.
BackupRunner::sweep_local(array(
	'output_dir' => $profile_out, 'base_dir' => $base, 'keep_local' => 7));

check(!is_dir($staged), 'a staged restore past the window is removed');
check(!file_exists($staged . '/chain.key'),
	'the recovered chain key goes with it — the part BackupNaming would not have matched');
check(is_dir($fresh) && file_exists($fresh . '/files-0000.tar.gz.enc'),
	'a workspace still inside the window is left alone — a restore may be mid-flight');

// It is resolved from the base, not the profile directory. A manager-profile
// run whose output_dir was used instead would never see the workspace at all,
// which is exactly how this was missed the first time.
$deep = $profile_out . '/' . BackupRunner::STAGED_RESTORE_PREFIX . BackupChain::DIR_PREFIX . '20260101_060000';
@mkdir($deep, 0700, true);
file_put_contents($deep . '/files-0000.tar.gz.enc', 'x');
touch($deep, time() - (30 * 86400));
BackupRunner::sweep_local(array(
	'output_dir' => $profile_out, 'base_dir' => $base, 'keep_local' => 7));
check(is_dir($deep),
	'and only under the base: stage_chain never writes one inside a profile directory');

// ── A full backup of nothing is said out loud ───────────────────────────────
section('A full a tenth the size of the last one is flagged, kept, and measured against');

require_once(PathHelper::getIncludePath('data/backup_history_class.php'));
require_once(PathHelper::getIncludePath('includes/BackupProfile.php'));
$size_slug = 'sizetest-' . substr(bin2hex(random_bytes(3)), 0, 6);
$size_plan = array('slug' => $size_slug, 'profile' => BackupProfile::SITE);
$size_row = function (int $files_bytes, int $level, string $when, string $outcome = 'success') use ($size_slug) {
	$row = new BackupHistory(NULL);
	$row->set('bkh_type', 'project');
	$row->set('bkh_slug', $size_slug);
	$row->set('bkh_profile', BackupProfile::SITE);
	$row->set('bkh_outcome', $outcome);
	$row->set('bkh_start_time', $when);
	$row->set('bkh_finish_time', $when);
	$row->set_artifacts(array(
		array('kind' => 'files', 'name' => 'files.tar.gz.enc', 'bytes' => $files_bytes, 'level' => $level),
		array('kind' => 'db', 'name' => 'db.sql.gz.enc', 'bytes' => 5000, 'level' => $level),
	));
	$row->save();
	harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $row->key);
	return $row;
};

check(BackupRunner::full_size_warning($size_plan, 32, 0) === '',
	'the first full ever has nothing to be measured against');

$size_row(800000000, 0, '2026-08-25 06:00:00');
$size_row(3000000, 1, '2026-08-26 06:00:00');   // an incremental: small by nature, never the yardstick
check(BackupRunner::full_size_warning($size_plan, 750000000, 0) === '',
	'a full near the previous full passes');
check(BackupRunner::full_size_warning($size_plan, 80000001, 0) === '',
	'just over a tenth passes');
$w = BackupRunner::full_size_warning($size_plan, 32, 0);
check($w !== '' && strpos($w, '32 B') !== false && strpos($w, 'last time') !== false,
	'a 32-byte full against 800 MB is flagged, naming both sizes', $w);
check(strpos(BackupRunner::full_size_warning($size_plan, 80000000, 0), 'against') !== false,
	'exactly a tenth is flagged');

// The yardstick is the previous FULL, not an incremental, and not a failed run.
$size_row(2, 0, '2026-08-27 06:00:00', 'failed');
check(BackupRunner::full_size_warning($size_plan, 750000000, 0) === '',
	'a failed run is not the yardstick');
$shrunk = $size_row(50000000, 0, '2026-08-28 06:00:00');
check(BackupRunner::full_size_warning($size_plan, 45000000, 0) === '',
	'after a real shrink, the next full is measured against the new size');
check(BackupRunner::full_size_warning($size_plan, 45000000, (int)$shrunk->key) !== '',
	'the row being recorded is excluded from its own comparison');

// ── Chain selection ─────────────────────────────────────────────────────────
section('A standalone run in the same profile does not end the open chain');

// getjoinery, 2026-09-05: a pre-restore whole-site dump on 08-30 wrote a
// success row with no chain id, the next run read that row as "no chain" and
// took a 464 MB full where a 70 MB incremental would have done.
require_once(PathHelper::getIncludePath('includes/BackupChain.php'));
$cc_slug  = 'chaintest-' . substr(bin2hex(random_bytes(3)), 0, 6);
$cc_dir   = harness_scratch_dir('backup_runner_chain');
$cc_chain = 'chain-20260830_044517';
@mkdir($cc_dir . '/' . $cc_chain, 0700, true);
$cc_manifest_path = $cc_dir . '/' . $cc_chain . '/' . BackupChain::MANIFEST_NAME;
BackupChain::write(BackupChain::start($cc_chain, $cc_slug, array('recipients' => array())), $cc_manifest_path);
$cc_plan = array('slug' => $cc_slug, 'profile' => BackupProfile::MANAGER, 'output_dir' => $cc_dir);

$cc_row = function (string $when, $chain_id, int $seq) use ($cc_slug) {
	$row = new BackupHistory(NULL);
	$row->set('bkh_type', 'project');
	$row->set('bkh_slug', $cc_slug);
	$row->set('bkh_profile', BackupProfile::MANAGER);
	$row->set('bkh_outcome', 'success');
	$row->set('bkh_start_time', $when);
	$row->set('bkh_finish_time', $when);
	if ($chain_id !== null) {
		$row->set('bkh_chain_id', $chain_id);
		$row->set('bkh_chain_seq', $seq);
	}
	$row->save();
	harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $row->key);
	return $row;
};
$cc_row('2026-08-30 04:45:00', $cc_chain, 0);
$cc_row('2026-08-30 23:20:00', null, 0);          // the standalone whole-site run, newer

$cc_call = new ReflectionMethod('BackupRunner', 'current_chain');
list($cc_id, $cc_found) = $cc_call->invoke(null, $cc_plan);
check($cc_id === $cc_chain,
	'the newest CHAIN run names the chain to extend, not the newest run of any kind', var_export($cc_id, true));
check(is_array($cc_found) && ($cc_found['chain_id'] ?? '') === $cc_chain,
	'and that chain\'s manifest is the one read');

@unlink($cc_manifest_path);
@rmdir($cc_dir . '/' . $cc_chain);
@rmdir($cc_dir);

harness_finish();
