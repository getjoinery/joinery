<?php
/** @joinery-test
 * name: backup_safety
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 300
 */
/**
 * The rules that stop retention deleting what a restore would need
 * (specs/storage_targets.md §9, F1 F2 F3), over the loopback S3 fixture:
 *
 *   - BackupSafety::confirm(): the newest point is never deleted; the newest
 *     verified point and everything newer stay; a point goes only once a pass
 *     CONFIRM_HOURS earlier found it surplus too; a whole-site backup goes only
 *     for a verified whole site, and only one whose files can be seen releases
 *   - a site that moved from chains to a full backup every time, one that backs
 *     up its database alone, and one that never verified a whole site
 *   - a site's chain retention: an old verified chain survives while newer
 *     unverified ones age; a first pass deletes nothing and the second deletes
 *     only what both found surplus, each from its bucket
 *   - a site with more runs than any one page: every surplus run goes, none
 *     the rule keeps does, and an offloaded file named only by its oldest
 *     kept run stays; the newest offloaded-files index is found past any
 *     number of runs without one, and tells what backup storage lost
 *   - the local sweep keeps backup files written after the newest run of
 *     their own kind that finished off-site, and every file when none ever did
 *   - what retention could not delete counts as a clean-up not finished, kept
 *     with since when and the storage's own answer, and said after three days
 *   - what a site's Backups page and the customer incident say
 *   - the broker records a verified run only for a finished one
 *
 * Run: php tests/backups/backup_safety_test.php
 *
 * @version 1.9 - its many rows go in one statement
 * @version 1.8 - no more rows than it takes to pass every page size and a thousand
 * @version 1.7 - a backup is released only by one that could replace it: a site that moved to a full backup every time,
 *                and one on database-only backups
 * @version 1.6 - both limits follow the schedule: a weekly site, and a customer's own as its row holds it
 * @version 1.5 - a clean-up the storage refuses is on record until one finishes, and said after about three days
 * @version 1.4 - a surplus backup whose target is gone does not stop the others being deleted
 * @version 1.3 - the newest offloaded-files index, past any number of runs without one
 * @version 1.2 - a site with years of runs: every one is seen, and nothing a kept run names goes
 * @version 1.1 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/s3_fixtures.php');

$H = 3600;
$D = 86400;

// ─────────────────────────────────────────────────────────────────────────
section('The decision: newest, verified, confirmed');

$now = 2000000000;
$pt = function ($item, $days_ago, $verified = false, $type = 'project', $complete = true) use ($now, $D) {
	return array('item' => $item, 'time' => $now - $days_ago * $D, 'verified' => $verified, 'type' => $type, 'complete' => $complete);
};
$points = array($pt('p1', 1), $pt('p10', 10), $pt('p20', 20), $pt('p30', 30));

$d = BackupSafety::confirm($points, array('p20', 'p30'), array(), $now);
check($d['delete'] === array() && $d['listed'] === array('p20' => $now, 'p30' => $now),
	'a first pass deletes nothing and lists what it found surplus', json_encode($d));
check(($d['held']['p20'] ?? '') === 'confirming', 'each waits to be confirmed');

$d = BackupSafety::confirm($points, array('p20', 'p30'), array('p20' => $now - 19 * $H, 'p30' => $now - 21 * $H), $now);
check($d['delete'] === array('p30'), 'a point goes once it was found surplus at least 20 hours before', json_encode($d));
check(($d['listed']['p20'] ?? 0) === $now - 19 * $H, 'one found 19 hours ago keeps its first-found time and waits');

$d = BackupSafety::confirm($points, array('p1', 'p30'), array('p1' => $now - 5 * $D, 'p30' => $now - 5 * $D), $now);
check($d['delete'] === array('p30') && ($d['held']['p1'] ?? '') === 'newest',
	'the newest point is never deleted, whatever the rule hands in', json_encode($d));

$vpoints = array($pt('p1', 1), $pt('p10', 10), $pt('p20', 20, true), $pt('p30', 30));
$d = BackupSafety::confirm($vpoints, array('p10', 'p20', 'p30'), array('p10' => 0, 'p20' => 0, 'p30' => 0), $now);
check($d['delete'] === array('p30') && ($d['held']['p20'] ?? '') === 'verified' && ($d['held']['p10'] ?? '') === 'verified',
	'the newest verified point and everything newer stay, however old', json_encode($d));
check(!isset($d['listed']['p20']), 'and a kept point is not listed, so it starts over if it becomes surplus again');

$d = BackupSafety::confirm($points, array('p20', 'p30'), array('p20' => 0, 'p30' => 0), $now, array($pt('other', 25, true)));
check($d['delete'] === array('p30'), 'a verified point of another family keeps everything newer than it here too', json_encode($d));
check(BackupSafety::protect_since($vpoints, 'project') === $now - 20 * $D, 'protect_since is the newest verified point\'s start');
check(BackupSafety::verify_alarm_days(7) === 8 && BackupSafety::verify_alarm_days(0) === 0, 'the verify alarm is a day past the interval, never when off');

// ─────────────────────────────────────────────────────────────────────────
section('The decision: released only by a backup that could replace it');

// What would go on a pass that confirms: every item was found surplus long ago.
$goes = function (array $points, array $surplus, array $others = array()) use ($now) {
	return BackupSafety::confirm($points, $surplus, array_fill_keys($surplus, 0), $now, $others)['delete'];
};
$mixed = array($pt('d1', 1, true, 'database'), $pt('d5', 5, false, 'database'), $pt('w10', 10), $pt('d15', 15, false, 'database'),
	$pt('w20', 20, true), $pt('d25', 25, false, 'database'), $pt('w30', 30), $pt('w40', 40, true));
$all = array('d5', 'w10', 'd15', 'w20', 'd25', 'w30', 'w40');
check($goes($mixed, $all) === array('d5', 'd15', 'd25', 'w30', 'w40'),
	'a passed database releases older databases only; the newest passed whole site keeps itself and every newer whole site', json_encode($goes($mixed, $all)));
$whole = array($pt('w1', 1, true), $pt('d5', 5, false, 'database'), $pt('d15', 15, true, 'database'), $pt('w20', 20));
check($goes($whole, array('d5', 'd15', 'w20')) === array('d15', 'w20'), 'a passed whole site releases an older database, whether that one passed or not',
	json_encode($goes($whole, array('d5', 'd15', 'w20'))));
$dumps = array($pt('d1', 1, true, 'database'), $pt('d5', 5, false, 'database'), $pt('w300', 300), $pt('w310', 310));
check($goes($dumps, array('d5', 'w300', 'w310')) === array('d5', 'w310'), 'the newest whole site stays though nothing ever verified one',
	json_encode($goes($dumps, array('d5', 'w300', 'w310'))));

// A verified backup nobody can see may hold, never release.
$seen60 = array($pt('w1', 1), $pt('w30', 30), $pt('w50', 50), $pt('w60', 60, true), $pt('w70', 70));
$gone40 = array($pt('w40', 40, true, 'project', false));
check($goes($seen60, array('w50', 'w60', 'w70'), $gone40) === array('w70'), 'one whose files are gone does not release the verified one still there',
	json_encode($goes($seen60, array('w50', 'w60', 'w70'), $gone40)));
$none = array($pt('w1', 1), $pt('w30', 30), $pt('w50', 50), $pt('w70', 70));
check($goes($none, array('w30', 'w50', 'w70'), $gone40) === array('w50', 'w70'), 'with no other it still keeps everything newer than it',
	json_encode($goes($none, array('w30', 'w50', 'w70'), $gone40)));
$dump_seen = array($pt('d5', 5, true, 'database'), $pt('w30', 30), $pt('w50', 50), $pt('w70', 70));
check($goes($dump_seen, array('w30', 'w50', 'w70'), $gone40) === array('w50', 'w70'), 'and does so for whole sites though a database is there and passed');
$half = array($pt('w1', 1, true, 'project', false), $pt('w2', 2), $pt('w3', 3), $pt('w60', 60, true), $pt('w70', 70));
check($goes($half, array('w2', 'w3', 'w60', 'w70')) === array('w70'), 'a passed backup with a file missing releases nothing and is not the newest',
	json_encode($goes($half, array('w2', 'w3', 'w60', 'w70'))));
$odd = array($pt('w1', 1, true), $pt('odd', 5, true, ''), $pt('d15', 15, true, 'database'), $pt('odd20', 20, false, ''));
check(BackupSafety::protect_since(array($odd[1]), 'database') === null && BackupSafety::protect_since(array($odd[2]), '') === null
	&& BackupSafety::protect_since($odd, '') === $now - 1 * $D, 'a type not known protects nothing, and only a whole site releases it');

check(!BackupSafety::releases('', array()) && !BackupSafety::releases('', array('database')), 'nothing passed: no old storage space is let go, an empty one neither');
check(BackupSafety::releases('project', array('project', 'database', '')), 'a passed whole site lets any old space go');
check(BackupSafety::releases('database', array('database')) && BackupSafety::releases('database', array())
	&& !BackupSafety::releases('database', array('database', 'project')) && !BackupSafety::releases('database', array('')),
	'a passed database only one that holds nothing but databases');

$window = array($pt('w1', 1), array('complete' => false) + $pt('left', 29), $pt('w35', 35), $pt('w45', 45));
check(BackupRunner::surplus($window, 28, $now) === array('w45'), 'a leftover does not stand for the newest backup before the window',
	json_encode(BackupRunner::surplus($window, 28, $now)));

// ─────────────────────────────────────────────────────────────────────────
section('What a site\'s Backups page says');

$w = BackupSafety::site_warnings($now - 10 * $D, $now - 3 * $D, $now - 2 * $D, 7, $now);
check(count($w) === 1 && $w[0]['kind'] === 'offsite' && $w[0]['since'] === $now - 3 * $D,
	'no run off-site for three nights is said, with when the last one was', json_encode($w));
$w = BackupSafety::site_warnings($now - 10 * $D, $now - 1 * $D, $now - 9 * $D, 7, $now);
check(count($w) === 1 && $w[0]['kind'] === 'verify', 'nothing verified for nine days on a weekly interval is said', json_encode($w));
$w = BackupSafety::site_warnings($now - 10 * $D, $now - 1 * $D, null, 0, $now);
check($w === array(), 'nothing is said about verification when it is switched off');
$w = BackupSafety::site_warnings($now - 1 * $D, null, null, 7, $now);
check($w === array(), 'a site whose first run was yesterday hears nothing yet');
check(BackupSafety::site_warnings(null, null, null, 7, $now) === array(), 'nor one that never ran');

// A weekly site: a week and two days between backups, and between a verify and
// the next backup there is to verify.
$kinds = function (?string $frequency, float $offsite, float $verified, int $every) use ($now, $D) {
	return array_column(BackupSafety::site_warnings($now - 60 * $D, (int)($now - $offsite * $D), (int)($now - $verified * $D), $every, $now, $frequency), 'kind');
};
check($kinds('weekly', 6.9, 6.9, 1) === array(), 'a weekly site verified daily hears nothing the night before its next backup', json_encode($kinds('weekly', 6.9, 6.9, 1)));
check($kinds('weekly', 9.1, 9.1, 1) === array('offsite', 'verify'), 'past nine days it hears both', json_encode($kinds('weekly', 9.1, 9.1, 1)));
check($kinds('weekly', 1, 30, 30) === array() && $kinds('weekly', 1, 31.1, 30) === array('verify'), 'a longer verify interval still decides');
check($kinds('daily', 2.1, 2.1, 1) === array('offsite', 'verify') && $kinds(null, 2.1, 2.1, 1) === array('offsite', 'verify'),
	'a daily site, and one whose schedule is not known, hear both after two days');

// What a customer's site says of its schedule, on its backup storage row.
$row = new ServiceTenant(NULL);
check($row->backup_frequency() === null && $row->verify_every_days() === BackupSafety::DEFAULT_VERIFY_EVERY_DAYS,
	'a customer that has not said its schedule: not known, at the shipped verify interval');
check($row->take_backup_schedule(array('backup_frequency' => 'weekly', 'verify_every_days' => 2))
	&& $row->backup_frequency() === 'weekly' && $row->verify_every_days() === 2, 'what it says is kept');
check(!$row->take_backup_schedule(array('backup_frequency' => 'weekly', 'verify_every_days' => 2)), 'and said again changes nothing');
check($row->take_backup_schedule(array('backup_frequency' => 'weekly', 'verify_every_days' => 0)) && $row->verify_every_days() === 0,
	'0 is never, not unknown');
$row->take_backup_schedule(array('backup_frequency' => 'fortnightly', 'verify_every_days' => 99999999999));
check($row->backup_frequency() === null && $row->verify_every_days() === 3650, 'a frequency not known here is not known, and the days are bounded',
	$row->backup_frequency() . ' ' . $row->verify_every_days());
$row->take_backup_schedule(array());
check($row->backup_frequency() === null && $row->verify_every_days() === BackupSafety::DEFAULT_VERIFY_EVERY_DAYS, 'a site that stops saying is not known again');

$c = IncidentSourceCustomerBackups::condition(array('acme.example' => array(array('kind' => 'verify', 'since' => null))));
check($c !== null && strpos($c['title'], 'acme.example') === 0 && strpos($c['title'], 'no backup has passed verification yet') !== false,
	'a customer with nothing verified is an incident naming it', json_encode($c));
check(IncidentSourceCustomerBackups::condition(array()) === null, 'no gaps, no incident');

// ─────────────────────────────────────────────────────────────────────────
section('A site\'s chain retention, over a bucket');

$fx = s3fx_start();
if ($fx === null) {
	harness_skip('site retention', 'could not start a local PHP HTTP server on 127.0.0.1');
	harness_finish();
}
harness_defer(function() use ($fx) { s3fx_stop($fx); });

$work = sys_get_temp_dir() . '/backup_safety_test_' . getmypid();
@mkdir($work . '/site', 0700, true);
harness_defer(function() use ($work) { exec('rm -rf ' . escapeshellarg($work)); });

$suffix = bin2hex(random_bytes(3));
$t = new BackupTarget(NULL);
$t->set('bkt_name', harness_fixture_name('Safety ' . $suffix));
$t->set('bkt_provider', 'generic');
$t->set('bkt_bucket', 'bkt');
$t->set('bkt_path_prefix', 'jb');
$t->set('bkt_credentials', s3fx_creds($fx));
$t->set('bkt_enabled', true);
$t->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $t->key);
$target = new BackupTarget($t->key, TRUE);

$slug = 'safety-' . getmypid();
$creds = s3fx_creds($fx);
$real_now = time();
// One chain, one run, one object in the bucket; started $days ago.
$chain = function ($days, $verified = false) use ($target, $slug, $creds, $real_now, $D, $work) {
	$cid = 'chain-' . gmdate('Ymd_His', $real_now - $days * $D);
	$key = 'jb/' . $slug . '/site/' . $cid . '/files-0000.tar.gz.enc';
	$tmp = $work . '/obj';
	file_put_contents($tmp, 'x' . $days);
	S3Signer::put_file($creds, 'bkt', '/' . $key, $tmp);
	$h = new BackupHistory(NULL);
	$h->set('bkh_type', 'project');
	$h->set('bkh_outcome', 'success');
	$h->set('bkh_slug', $slug);
	$h->set('bkh_profile', 'site');
	$h->set('bkh_destination', 'target');
	$h->set('bkh_bkt_backup_target_id', $target->key);
	$h->set('bkh_target_name', $target->get('bkt_name'));
	$h->set('bkh_chain_id', $cid);
	$h->set('bkh_chain_seq', 0);
	$h->set('bkh_start_time', gmdate('Y-m-d H:i:s', $real_now - $days * $D));
	$h->set('bkh_upload_time', gmdate('Y-m-d H:i:s', $real_now - $days * $D + 600));
	$h->set_artifacts(array(array('name' => 'files-0000.tar.gz.enc', 'kind' => 'files', 'key' => $key)));
	if ($verified) {
		$h->set('bkh_verify_outcome', 'pass');
		$h->set('bkh_verify_time', gmdate('Y-m-d H:i:s', $real_now - $days * $D + 3600));
		$h->set('bkh_verify_level', 2);
	}
	$h->save();
	harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $h->key);
	return array('cid' => $cid, 'key' => $key, 'row' => (int)$h->key);
};
$in_bucket = function ($key) use ($fx) { return s3fx_object($fx, 'bkt', '/' . $key) !== null; };
$plan = array('slug' => $slug, 'profile' => 'site', 'keep_days' => 1, 'prunes_cloud' => true,
	'destination' => 'target', 'target' => $target, 'output_dir' => $work . '/site', 'objects' => false);

$c40 = $chain(40, true);
$c30 = $chain(30);
$c20 = $chain(20);
$c10 = $chain(10);
$idx = null;

$n = BackupRunner::enforce_chain_retention($plan, $idx);
check($n === 0, 'a first pass deletes nothing', (string)$n);
$n = BackupRunner::enforce_chain_retention($plan, $idx, $real_now + 21 * $H);
check($n === 0 && $in_bucket($c40['key']) && $in_bucket($c30['key']) && $in_bucket($c20['key']),
	'an old verified chain survives a day later, and so does everything newer', (string)$n);
check((string)(new BackupHistory($c30['row'], TRUE))->get('bkh_surplus_time') === '',
	'a chain the verified one protects is not marked surplus');

// A newer chain is verified: the two older ones are surplus now, found so now.
DbConnector::get_instance()->get_db_link()->prepare("UPDATE bkh_backup_history SET bkh_verify_outcome = 'pass',
	bkh_verify_time = now(), bkh_verify_level = 2 WHERE bkh_backup_history_id = ?")->execute(array($c20['row']));
$n = BackupRunner::enforce_chain_retention($plan, $idx, $real_now + 22 * $H);
check($n === 0 && $in_bucket($c40['key']) && $in_bucket($c30['key']), 'once a newer chain is verified, the older ones wait a day');
check((string)(new BackupHistory($c30['row'], TRUE))->get('bkh_surplus_time') !== '', 'and their rows say when they were found surplus');

// Before the confirming pass, the newest chain is verified too: the one between
// becomes surplus, found so only now.
DbConnector::get_instance()->get_db_link()->prepare("UPDATE bkh_backup_history SET bkh_verify_outcome = 'pass',
	bkh_verify_time = now(), bkh_verify_level = 2 WHERE bkh_backup_history_id = ?")->execute(array($c10['row']));
$n = BackupRunner::enforce_chain_retention($plan, $idx, $real_now + 43 * $H);
check($n === 2 && !$in_bucket($c40['key']) && !$in_bucket($c30['key']),
	'the second pass deletes the two both passes found surplus, from the bucket', (string)$n);
check($in_bucket($c20['key']) && $in_bucket($c10['key']), 'the chain found surplus only now stays, and the newest stays');
check((new BackupHistory($c40['row'], TRUE))->get('bkh_pruned_time') !== null, 'the deleted runs are recorded as pruned');

// ─────────────────────────────────────────────────────────────────────────
section('A backup that cannot be looked at does not stop the rest');

// Two families, each with a run whose target is on record nowhere any more:
// asking when it may be deleted throws. The others are deleted all the same.
$lost = 'safety-lost-' . getmypid();
$l_plan = array_merge($plan, array('slug' => $lost));
$l_row = function ($days, $chained, $target_id) use ($lost, $target, $creds, $real_now, $D, $work) {
	$name = 'run-' . $days . '.tar.gz.enc';
	$cid = 'chain-' . gmdate('Ymd_His', $real_now - $days * $D);
	$key = 'jb/' . $lost . '/site/' . ($chained ? $cid . '/' : '') . $name;
	file_put_contents($work . '/obj', 'x');
	S3Signer::put_file($creds, 'bkt', '/' . $key, $work . '/obj');
	$h = new BackupHistory(NULL);
	foreach (array('bkh_type' => 'project', 'bkh_outcome' => 'success', 'bkh_slug' => $lost, 'bkh_profile' => 'site', 'bkh_destination' => 'target',
		'bkh_bkt_backup_target_id' => $target_id, 'bkh_target_name' => $target->get('bkt_name'),
		'bkh_start_time' => gmdate('Y-m-d H:i:s', $real_now - $days * $D), 'bkh_upload_time' => gmdate('Y-m-d H:i:s', $real_now - $days * $D + 600),
		'bkh_verify_outcome' => $days === 10 ? 'pass' : null, 'bkh_verify_time' => $days === 10 ? gmdate('Y-m-d H:i:s', $real_now - $days * $D + 3600) : null,
		'bkh_surplus_time' => $days > 10 ? gmdate('Y-m-d H:i:s', $real_now - 30 * 3600) : null) as $k => $v) { $h->set($k, $v); }
	if ($chained) { $h->set('bkh_chain_id', $cid); $h->set('bkh_chain_seq', 0); }
	$h->set_artifacts(array(array('name' => $name, 'kind' => $chained ? 'files' : 'archive', 'key' => $key)));
	$h->save();
	harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $h->key);
	return array('key' => $key, 'row' => (int)$h->key);
};
foreach (array('chain' => true, 'standalone run' => false) as $kind => $chained) {
	$l_row(10, $chained, $target->key);
	$gone_target = $l_row(30, $chained, null);
	$l_old = $l_row(40, $chained, $target->key);
	$threw = '';
	try {
		$n = $chained ? BackupRunner::enforce_chain_retention($l_plan, $idx, $real_now) : BackupRunner::enforce_cloud_retention($l_plan, $idx, $real_now);
	} catch (\Throwable $e) { $n = -1; $threw = $e->getMessage(); }
	check($n === 1 && !$in_bucket($l_old['key']) && $in_bucket($gone_target['key']) && !(new BackupHistory($gone_target['row'], TRUE))->get('bkh_pruned_time'),
		'a surplus ' . $kind . ' whose target is gone is left and logged, and the older one still goes', $n . ' ' . $threw);
}

// ─────────────────────────────────────────────────────────────────────────
section('A clean-up the storage refuses every night');

// Storage whose key may write and not delete. The run after which it is tried
// is a good one, so only the record says it goes on.
$wo = s3fx_start(array('FIXTURE_WRITE_ONLY_KEY' => '1'));
if ($wo === null) {
	harness_skip('refused clean-up', 'could not start a second local PHP HTTP server on 127.0.0.1');
} else {
	harness_defer(function() use ($wo) { s3fx_stop($wo); });
	$wo_creds = s3fx_creds($wo);
	$refusing = $wo_creds; $refusing['access_key'] = 'wo-' . $refusing['access_key'];
	$wt = new BackupTarget(NULL);
	foreach (array('bkt_name' => harness_fixture_name('Refusing ' . $suffix), 'bkt_provider' => 'generic', 'bkt_bucket' => 'bkt',
		'bkt_path_prefix' => 'jb', 'bkt_credentials' => $refusing, 'bkt_enabled' => true) as $k => $v) { $wt->set($k, $v); }
	$wt->save();
	harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $wt->key);
	$wo_slug = 'safety-refused-' . getmypid();
	foreach (array(10, 40, 50) as $days) {
		$name = 'run-' . $days . '.tar.gz.enc';
		$key = 'jb/' . $wo_slug . '/site/' . $name;
		file_put_contents($work . '/obj', 'x');
		S3Signer::put_file($wo_creds, 'bkt', '/' . $key, $work . '/obj');
		$h = new BackupHistory(NULL);
		foreach (array('bkh_type' => 'project', 'bkh_outcome' => 'success', 'bkh_slug' => $wo_slug, 'bkh_profile' => 'site', 'bkh_destination' => 'target',
			'bkh_bkt_backup_target_id' => $wt->key, 'bkh_target_name' => $wt->get('bkt_name'),
			'bkh_start_time' => gmdate('Y-m-d H:i:s', $real_now - $days * $D), 'bkh_upload_time' => gmdate('Y-m-d H:i:s', $real_now - $days * $D + 600),
			'bkh_verify_outcome' => $days === 10 ? 'pass' : null, 'bkh_verify_time' => $days === 10 ? gmdate('Y-m-d H:i:s', $real_now - $days * $D + 3600) : null,
			'bkh_surplus_time' => $days > 10 ? gmdate('Y-m-d H:i:s', $real_now - 30 * $H) : null) as $k => $v) { $h->set($k, $v); }
		$h->set_artifacts(array(array('name' => $name, 'kind' => 'archive', 'key' => $key)));
		$h->save();
		harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $h->key);
	}
	$wo_plan = array_merge($plan, array('slug' => $wo_slug, 'target' => new BackupTarget($wt->key, TRUE), 'output_dir' => $work . '/refused',
		'base_dir' => $work, 'keep_local' => 0));
	@mkdir($wo_plan['output_dir'], 0700, true);
	$clean_up = new ReflectionMethod('BackupRunner', 'clean_up');
	$said = $clean_up->invoke(null, $wo_plan, 'backup');
	check(strpos($said, 'cleaning up did not finish and is tried again by the next run (old standalone backups: ') !== false
		&& strpos($said, '403') !== false && strpos($said, ', and 1 more') !== false,
		'two old backups the storage would not delete are said, with its answer', $said);
	$file = $wo_plan['output_dir'] . '/' . BackupCleanup::FILE;
	$held = json_decode((string)@file_get_contents($file), true);
	check(isset($held['old standalone backups']) && BackupCleanup::standing($wo_plan['output_dir']) === array(), 'the first night is on record, and said nowhere else', json_encode($held));

	// The nights after, each trying again.
	$part = 'old standalone backups';
	$t0 = (int)($held[$part]['since'] ?? 0);
	BackupCleanup::note($wo_plan['output_dir'], array($part => 'HTTP 403'), $t0 + 2 * $D);
	check(BackupCleanup::standing($wo_plan['output_dir'], $t0 + 2 * $D) === array(), 'nor on the third night');
	BackupCleanup::note($wo_plan['output_dir'], array($part => 'HTTP 403 again'), $t0 + 3 * $D - 1200);
	$standing = BackupCleanup::standing($wo_plan['output_dir'], $t0 + 3 * $D);
	check(($standing[$part] ?? null) === array('since' => $t0, 'why' => 'HTTP 403 again'), 'the fourth is said, twenty minutes early or not, since the first', json_encode($standing));
	check(BackupCleanup::words($standing) === $part . ', since ' . gmdate('Y-m-d H:i', $t0) . ' UTC (HTTP 403 again)', 'which part, since when and why', BackupCleanup::words($standing));
	check(BackupCleanup::standing($wo_plan['output_dir'], $t0 + 12 * $D) === array(), 'nine days with no backup trying it, and it says nothing');

	// Storage that deletes again.
	$wt->set('bkt_credentials', $wo_creds);
	$wt->save();
	$wo_plan['target'] = new BackupTarget($wt->key, TRUE);
	$said = $clean_up->invoke(null, $wo_plan, 'backup');
	check(strpos($said, 'pruned 2 old backups') !== false && strpos($said, 'did not finish') === false && !is_file($file),
		'one clean-up that finishes forgets it', $said);
}

// ─────────────────────────────────────────────────────────────────────────
section('A site with years of runs');

// Standalone runs a day apart, more than any one page of history. Runs whose
// objects are asked about have them in the bucket; for the rest a delete of an
// object that is not there is a delete done.
$years = 'safety-years-' . getmypid();
$y_plan = array_merge($plan, array('slug' => $years, 'keep_days' => 30));
// Over a thousand rows: made in one transaction a batch, and removed in one
// statement, which leaves nothing behind: no deletion rule starts at a run.
$db = DbConnector::get_instance()->get_db_link();
$y_rows = array();
harness_defer(function () use (&$y_rows, $db) {
	if ($db->inTransaction()) { $db->rollBack(); }
	$db->prepare('DELETE FROM bkh_backup_history WHERE bkh_backup_history_id = ANY(?::bigint[])')->execute(array('{' . implode(',', $y_rows) . '}'));
});
$y_row = function (array $o) use ($target, $years, &$y_rows, $fx) {
	static $n = 0;
	if (!isset($o['artifacts'])) {
		// One archive, stored: written straight into the fixture, a request each would take minutes.
		$key = 'jb/' . ($o['slug'] ?? $years) . '/site/' . (isset($o['chain']) ? $o['chain'] . '/' : '') . 'row-' . (++$n) . '.tar.gz.enc';
		$file = s3fx_object_file($fx['dir'], 'bkt', '/' . $key);
		file_put_contents($file, 'x');
		file_put_contents($file . '.key', 'bkt/' . $key);
		$o['artifacts'] = array(array('name' => basename($key), 'kind' => 'archive', 'key' => $key));
	}
	$h = new BackupHistory(NULL);
	$h->set('bkh_type', $o['type'] ?? 'project');
	$h->set('bkh_outcome', $o['outcome'] ?? 'success');
	$h->set('bkh_slug', $o['slug'] ?? $years);
	$h->set('bkh_profile', $o['profile'] ?? 'site');
	$h->set('bkh_destination', 'target');
	$h->set('bkh_bkt_backup_target_id', $target->key);
	$h->set('bkh_target_name', $target->get('bkt_name'));
	if (isset($o['chain'])) { $h->set('bkh_chain_id', $o['chain']); $h->set('bkh_chain_seq', $o['seq'] ?? 0); }
	$h->set('bkh_start_time', gmdate('Y-m-d H:i:s', $o['time']));
	if (!array_key_exists('up', $o) || $o['up']) { $h->set('bkh_upload_time', gmdate('Y-m-d H:i:s', $o['time'] + 600)); }
	$h->set_artifacts($o['artifacts']);
	if (!empty($o['verified'])) { $h->set('bkh_verify_outcome', 'pass'); $h->set('bkh_verify_time', gmdate('Y-m-d H:i:s', $o['time'] + 3600)); }
	$h->save();
	$y_rows[] = (int)$h->key;
	return (int)$h->key;
};
$put = function ($key, $body) use ($creds, $work) {
	file_put_contents($work . '/obj', $body);
	S3Signer::put_file($creds, 'bkt', '/' . $key, $work . '/obj');
	return $key;
};
$still = function (array $rows) {
	$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT count(*) FROM bkh_backup_history
		WHERE bkh_delete_time IS NULL AND bkh_backup_history_id = ANY(?::bigint[])");
	$q->execute(array('{' . implode(',', $rows) . '}'));
	return (int)$q->fetchColumn();
};
$day = array();
$db->beginTransaction();
for ($i = 0; $i < 560; $i++) {
	$time = $real_now - $i * $D - 3600;
	$key = 'jb/' . $years . '/site/run-' . $i . '.tar.gz.enc';
	if (in_array($i, array(0, 300, 301, 559), true)) { $put($key, 'run ' . $i); }
	// One day in the middle is the newest run proven restorable.
	$day[$i] = $y_row(array('time' => $time, 'verified' => $i === 300, 'artifacts' => array(
		array('name' => 'run-' . $i . '.tar.gz.enc', 'kind' => 'archive', 'key' => $key))));
}
// Rows retention has no say over: another party's, another site's, one that
// failed, one that never left the machine.
$others = array(
	$y_row(array('time' => $real_now - 900 * $D, 'profile' => 'manager')),
	$y_row(array('time' => $real_now - 900 * $D, 'slug' => $years . '-b')),
	$y_row(array('time' => $real_now - 900 * $D, 'outcome' => 'failed')),
	$y_row(array('time' => $real_now - 900 * $D, 'up' => false)),
);
$db->commit();
$mem = memory_get_usage();
$kept_rows = BackupHistory::kept_offsite($years, 'site');
$per_row = (memory_get_usage() - $mem) / max(1, count($kept_rows));
check(count($kept_rows) === 560, 'every kept run of the site is read, and no one else\'s', (string)count($kept_rows));
check($per_row < 2048, 'at a cost per run that tens of thousands can bear', (int)$per_row . ' bytes a run');
unset($kept_rows);

$n = BackupRunner::enforce_cloud_retention($y_plan, $idx, $real_now);
check($n === 0 && $still($day) === 560, 'the first pass deletes none of them', (string)$n);
$marked = (int)DbConnector::get_instance()->get_db_link()->query("SELECT count(*) FROM bkh_backup_history
	WHERE bkh_surplus_time IS NOT NULL AND bkh_slug = '" . $years . "'")->fetchColumn();
check($marked === 259, 'it finds surplus every run older than the newest proven one', (string)$marked);
$n = BackupRunner::enforce_cloud_retention($y_plan, $idx, $real_now + 19 * $H);
check($n === 0 && $still($day) === 560, 'nor does one 19 hours later');
$n = BackupRunner::enforce_cloud_retention($y_plan, $idx, $real_now + 21 * $H);
check($n === 259 && $still(array_slice($day, 301)) === 0,
	'a day later every one of them goes, the oldest too', $n . ' deleted, ' . $still(array_slice($day, 301)) . ' left');
check($still(array_slice($day, 0, 301)) === 301, 'the proven run and all the newer ones stay');
check($in_bucket('jb/' . $years . '/site/run-0.tar.gz.enc') && $in_bucket('jb/' . $years . '/site/run-300.tar.gz.enc')
	&& !$in_bucket('jb/' . $years . '/site/run-301.tar.gz.enc') && !$in_bucket('jb/' . $years . '/site/run-559.tar.gz.enc'),
	'and so in the bucket');
check($still($others) === 4, 'no run of another party or site, and none that never got there, is touched');
$n = BackupRunner::enforce_cloud_retention($y_plan, $idx, $real_now + 60 * $H);
check($n === 0 && $still($day) === 301, 'a later pass finds no more', (string)$n);

// Chains, and the files their indexes name: ten the window keeps, 1050 runs in
// all, and one older. The oldest kept chain alone names one of the files, in
// its first run, the 1050th row.
$oslug = 'safety-files-' . getmypid();
$obase = 'jb/' . $oslug . '/site/';
$epoch = 'epoch-20250101_000000';
$o_plan = array_merge($plan, array('slug' => $oslug, 'keep_days' => 30, 'objects' => true,
	'base_dir' => $work, 'output_dir' => $work . '/site'));
$index = function ($chain, array $names) use ($put, $obase, $epoch) {
	$objects = array();
	foreach ($names as $name) {
		$objects[] = array('name' => $name, 'sha256' => str_repeat('a', 64), 'bytes' => 3, 'epoch' => $epoch, 'stored' => true,
			'object_sha256' => str_repeat('b', 64), 'object_bytes' => 3);
	}
	return $put($obase . $chain . '/objects-0000.json.gz', gzencode(json_encode(array('version' => 1, 'objects' => $objects))));
};
foreach (array('both.jpg', 'oldest_kept.jpg', 'gone.jpg') as $f) { $put($obase . 'objects/' . $epoch . '/' . $f . '.enc', $f); }
$chains = array();
$db->beginTransaction();
for ($c = 0; $c < 11; $c++) {
	$cid = 'chain-years-' . $c;
	// Chain 0 is the newest; chain 9, 32 days old, covers the window's first day.
	$start = $real_now - ($c < 10 ? 3 * $c + 5 : 60) * $D;
	$names = $c === 10 ? array('both.jpg', 'oldest_kept.jpg', 'gone.jpg') : ($c === 9 ? array('both.jpg', 'oldest_kept.jpg') : array('both.jpg'));
	$key = $index($cid, $names);
	$chains[$c] = array('cid' => $cid, 'key' => $key, 'rows' => array());
	for ($seq = 0; $seq < 105; $seq++) {
		// Only the full of a chain names files, so its row is the one that counts.
		$chains[$c]['rows'][] = $y_row(array('slug' => $oslug, 'chain' => $cid, 'seq' => $seq, 'time' => $start + $seq * 1500,
			'artifacts' => $seq === 0 ? array(array('name' => 'objects-0000.json.gz', 'kind' => 'objects', 'key' => $key)) : array()));
	}
}
$db->commit();
$ix = array();
$n = BackupRunner::enforce_chain_retention($o_plan, $ix, $real_now);
check($n === 0, 'the first pass deletes no chain', (string)$n);
$ix = array();
$n = BackupRunner::enforce_chain_retention($o_plan, $ix, $real_now + 21 * $H);
check($n === 1 && $still($chains[10]['rows']) === 0 && !$in_bucket($chains[10]['key']),
	'the one chain older than the window needs goes, though it lies past a thousand newer runs', (string)$n);
$left = 0;
for ($c = 0; $c < 10; $c++) { $left += $still($chains[$c]['rows']); }
check($left === 1050, 'every run of the kept chains stays', (string)$left);
$n = BackupRunner::enforce_object_retention($o_plan, $ix);
$obj = function ($f) use ($in_bucket, $obase, $epoch) { return $in_bucket($obase . 'objects/' . $epoch . '/' . $f . '.enc'); };
check($n === 1 && !$obj('gone.jpg'), 'an offloaded file only the deleted chain named goes', (string)$n);
check($obj('both.jpg') && $obj('oldest_kept.jpg'), 'one a kept chain names stays, also when only the oldest names it');

// The newest index is 104 runs back, more than a page. It is what tells a file backup storage
// lost, which is then stored again under a new key, never the old one.
$previous = new ReflectionMethod('BackupRunner', 'previous_index_key');
$newest_index = $previous->invoke(null, $o_plan);
check($newest_index === $chains[0]['key'], 'the newest index is found past 104 runs that carry none', $newest_index);
S3Signer::delete($creds, 'bkt', '/' . $obase . 'objects/' . $epoch . '/both.jpg.enc');
$picture = BackupObjects::held($o_plan, $newest_index);
check($picture['lost'] === array($epoch . '/both.jpg') && $picture['lost_epochs'] === array($epoch),
	'and by it a file backup storage no longer holds is known lost, with the key it was stored under', json_encode(array_intersect_key($picture, array('lost' => 1, 'lost_epochs' => 1))));
check($previous->invoke(null, array_merge($o_plan, array('slug' => $years))) === '', 'a site with three hundred runs and no index has none');

// ─────────────────────────────────────────────────────────────────────────
section('A site that moved from chains to a full backup every time');

$listed_of = function (array $rows) {
	$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT bkh_backup_history_id FROM bkh_backup_history
		WHERE bkh_surplus_time IS NOT NULL AND bkh_delete_time IS NULL AND bkh_backup_history_id = ANY(?::bigint[])");
	$q->execute(array('{' . implode(',', $rows) . '}'));
	$ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
	$out = array_keys(array_intersect($rows, $ids));
	sort($out);
	return $out;
};
$pass = function (int $id) { DbConnector::get_instance()->get_db_link()->prepare("UPDATE bkh_backup_history SET bkh_verify_outcome = 'pass',
	bkh_verify_time = now(), bkh_verify_level = 2 WHERE bkh_backup_history_id = ?")->execute(array($id)); };
$both = function (array $a_plan, $at) use (&$idx) {
	return BackupRunner::enforce_chain_retention($a_plan, $idx, $at) + BackupRunner::enforce_cloud_retention($a_plan, $idx, $at);
};
$moved = 'safety-moved-' . getmypid();
$m_plan = array_merge($plan, array('slug' => $moved, 'keep_days' => 28));
$db->beginTransaction();
$m_chain = $y_row(array('slug' => $moved, 'chain' => 'chain-moved-60', 'time' => $real_now - 60 * $D - 7200, 'verified' => true));
$nights = array();
for ($i = 0; $i < 60; $i++) { $nights[$i] = $y_row(array('slug' => $moved, 'time' => $real_now - $i * $D - 3600)); }
$db->commit();
$n = $both($m_plan, $real_now);
$n += $both($m_plan, $real_now + 21 * $H);
check($n === 0 && $listed_of($nights) === array(), 'while only the old chain is verified, all 60 nights stay and none is found surplus', (string)$n);
$pass($nights[0]);
$n = $both($m_plan, $real_now + 22 * $H);
check($n === 0 && $listed_of($nights) === range(29, 59), 'the first pass after a night is verified deletes none, and finds surplus the ones the window lets go',
	$n . ' deleted, ' . count($listed_of($nights)) . ' found surplus');
$n = $both($m_plan, $real_now + 41 * $H);
check($n === 0 && $still($nights) === 60 && $still(array($m_chain)) === 1, '19 hours on, still none', (string)$n);
$n = $both($m_plan, $real_now + 43 * $H);
check($n === 31 && $still(array_slice($nights, 0, 29)) === 29 && $still(array_slice($nights, 29)) === 0,
	'21 hours on, exactly those outside the window go; the newest before it stays, as does the verified one', (string)$n);
check($still(array($m_chain)) === 1, 'and the newest chain');

section('A site whose newest passes are of its database alone');
$types = 'safety-types-' . getmypid();
$t_plan = array_merge($plan, array('slug' => $types, 'keep_days' => 7));
$t_row = function ($days, $type, $verified = false) use ($y_row, $types, $real_now, $D) {
	return $y_row(array('slug' => $types, 'type' => $type, 'time' => $real_now - $days * $D, 'verified' => $verified));
};
$w = array(70 => $t_row(70, 'project'), 60 => $t_row(60, 'project', true), 50 => $t_row(50, 'project'), 40 => $t_row(40, 'project'));
$d_rows = array(30 => $t_row(30, 'database'), 20 => $t_row(20, 'database'), 10 => $t_row(10, 'database'), 1 => $t_row(1, 'database', true));
$n = $both($t_plan, $real_now);
check($listed_of($w) === array(70) && $listed_of($d_rows) === array(20, 30),
	'a passed database finds older databases surplus; the whole sites since the last verified one are not', json_encode(array($listed_of($w), $listed_of($d_rows))));
$n = $both($t_plan, $real_now + 21 * $H);
check($n === 3 && $still(array($w[60], $w[50], $w[40])) === 3 && $still(array($d_rows[10], $d_rows[1])) === 2,
	'and a day later no whole-site backup has gone for it', (string)$n);
$late = $t_row(0.5, 'project', true);
$n = $both($t_plan, $real_now + 22 * $H);
check($listed_of($w) === array(40, 50, 60) && $listed_of($d_rows) === array(), 'a passed whole site does release the older whole sites',
	json_encode(array($listed_of($w), $listed_of($d_rows))));
$old_dump_row = $t_row(12, 'database');
$n = $both($t_plan, $real_now + 23 * $H);
check($listed_of(array(12 => $old_dump_row)) === array(12), 'and an older database-only one');

section('A site on database-only backups for a year, none of its whole sites ever verified');
$year = 'safety-year-' . getmypid();
$yr_plan = array_merge($plan, array('slug' => $year, 'keep_days' => 28));
$db->beginTransaction();
$yr_w = array();
foreach (array(368, 367, 366) as $i) { $yr_w[$i] = $y_row(array('slug' => $year, 'time' => $real_now - $i * $D)); }
$yr_d = array();
for ($i = 0; $i < 60; $i++) { $yr_d[$i] = $y_row(array('slug' => $year, 'type' => 'database', 'time' => $real_now - $i * $D - 3600)); }
$db->commit();
$both($yr_plan, $real_now);
check($listed_of($yr_w) === array(367, 368), 'the newest whole site is not even found surplus', json_encode($listed_of($yr_w)));
$both($yr_plan, $real_now + 21 * $H);
check($still(array($yr_w[366])) === 1 && $still(array($yr_w[367], $yr_w[368])) === 0, 'and is still there when the ones before it have gone');
$pass($yr_d[0]);
$both($yr_plan, $real_now + 22 * $H);
$both($yr_plan, $real_now + 60 * $H);
check($still(array($yr_w[366])) === 1 && $still($yr_d) === 29, 'also once a database passed', $still($yr_d) . ' databases left');

section('A backup whose files somebody deleted in the bucket');
$gutted = 'safety-gutted-' . getmypid();
$g_plan = array_merge($plan, array('slug' => $gutted, 'keep_days' => 28));
$stored_as = function (int $id): string { return '/' . (new BackupHistory($id, TRUE))->object_keys()[0]; };
foreach (array('chain' => true, 'standalone run' => false) as $kind => $chained) {
	$g = array();
	foreach (array(1 => false, 35 => false, 40 => true, 50 => false, 60 => true, 70 => false) as $days => $verified) {
		$g[$days] = $y_row(array('slug' => $gutted, 'time' => $real_now - $days * $D, 'verified' => $verified) + ($chained ? array('chain' => 'chain-gutted-' . $days) : array()));
	}
	S3Signer::delete($creds, 'bkt', $stored_as($g[40]));
	$both($g_plan, $real_now);
	$both($g_plan, $real_now + 21 * $H);
	check($still(array($g[1], $g[35], $g[50], $g[60])) === 4 && $still(array($g[70])) === 0,
		'a verified ' . $kind . ' that is gone lets nothing go; the one verified before it does', json_encode(array($still(array($g[60])), $still(array($g[70])))));
	foreach ($g as $id) { (new BackupHistory($id, TRUE))->soft_delete(); }
}
$g = array();
foreach (array(40, 50, 60) as $days) { $g[$days] = $y_row(array('slug' => $gutted, 'time' => $real_now - $days * $D)); }
S3Signer::delete($creds, 'bkt', $stored_as($g[40]));
$both($g_plan, $real_now);
$both($g_plan, $real_now + 21 * $H);
check($still(array($g[50])) === 1 && $still(array($g[60])) === 0, 'where the newest is gone, the newest that is there stays', (string)$still($g));
// The same across a site's two kinds of backup, each judged with the other beside it.
foreach (array('standalone run' => false, 'chain' => true) as $kind => $newer_chained) {
	foreach (array(true, false) as $delete) {
		$g = array();
		foreach (array(60 => true, 50 => false, 40 => true, 1 => false) as $days => $verified) {
			$chained = ($days >= 50) !== $newer_chained;
			$g[$days] = $y_row(array('slug' => $gutted, 'time' => $real_now - $days * $D, 'verified' => $verified)
				+ ($chained ? array('chain' => 'chain-two-' . $kind[0] . (int)$delete . '-' . $days) : array()));
		}
		if ($delete) { S3Signer::delete($creds, 'bkt', $stored_as($g[40])); }
		$both($g_plan, $real_now);
		$both($g_plan, $real_now + 21 * $H);
		check($still(array($g[60])) === (int)$delete && $still(array($g[50], $g[1])) === 2, $delete
			? 'a verified ' . $kind . ' that is gone releases nothing of the other kind either'
			: 'one that is there does release what is older of the other kind, all but its newest', json_encode(array_map(function ($id) use ($still) { return $still(array($id)); }, $g)));
		foreach ($g as $id) { (new BackupHistory($id, TRUE))->soft_delete(); }
	}
}

section('What a decision leans on is looked into, and no more');
$asked = array();
$say = function (array $answers) use (&$asked) {
	$asked = array();
	return function (string $item) use ($answers, &$asked) { $asked[] = $item; return array_key_exists($item, $answers) ? $answers[$item] : true; };
};
$pt = function ($item, $days, $verified = false, $type = 'project') use ($real_now, $D) {
	return array('item' => $item, 'time' => $real_now - $days * $D, 'type' => $type, 'verified' => $verified, 'complete' => true);
};
$six = array($pt('a', 1), $pt('b', 35), $pt('c', 40, true), $pt('d', 50), $pt('e', 60, true), $pt('f', 70));
$old = array('c' => $real_now - 30 * $H, 'd' => $real_now - 30 * $H, 'e' => $real_now - 30 * $H, 'f' => $real_now - 30 * $H);
$x = BackupSafety::confirm($six, array('c', 'd', 'e', 'f'), $old, $real_now, array(), $say(array()));
check($x['delete'] === array('d', 'e', 'f') && $asked === array('a', 'c'), 'two are asked about: the newest and the newest verified one', json_encode(array($x['delete'], $asked)));
$x = BackupSafety::confirm($six, array('c', 'd', 'e', 'f'), $old, $real_now, array(), $say(array('c' => false)));
check($x['delete'] === array('f') && $asked === array('a', 'c', 'e'), 'one not all there releases nothing, and the next verified one is asked', json_encode(array($x['delete'], $asked)));
$x = BackupSafety::confirm($six, array('c', 'd', 'e', 'f'), $old, $real_now, array(), $say(array('c' => null)));
check($x['delete'] === array() && $x['listed'] === $old && $x['held']['f'] === 'unseen', 'storage that does not answer lets nothing go, and what was found surplus keeps its time', json_encode($x));
$beside = array($pt('p', 20, true), $pt('q', 30, true), array('complete' => false) + $pt('r', 10, true));
$x = BackupSafety::confirm($six, array('c', 'd', 'e', 'f'), $old, $real_now, $beside, $say(array('p' => false)));
check($x['delete'] === array('c', 'd', 'e', 'f') && $asked === array('a', 'c', 'p', 'q'),
	'another kind of the same site is asked the same way, but for one that is known not to be seen', json_encode(array($x['delete'], $asked)));
$x = BackupSafety::confirm($six, array('c', 'd', 'e', 'f'), $old, $real_now, $beside, $say(array('p' => null)));
check($x['delete'] === array() && $x['listed'] === $old, 'and no answer about it lets nothing go either', json_encode($x));
$x = BackupSafety::confirm($six, array(), $old, $real_now, array(), $say(array()));
check($asked === array(), 'and nothing is asked when nothing is surplus');

// ─────────────────────────────────────────────────────────────────────────
section('The local sweep keeps what never went offsite');

$sweep_dir = $work . '/sweep';
@mkdir($sweep_dir, 0700, true);
$file = function ($name, $days_ago) use ($sweep_dir, $real_now, $D) {
	$p = $sweep_dir . '/' . $name;
	file_put_contents($p, 'x');
	touch($p, $real_now - (int)round($days_ago * $D));
	return $p;
};
// The newest run that finished off-site uploaded 6 days ago (c10 is the
// newest off-site row of this slug, 10 days ago; this one is newer).
$up = new BackupHistory(NULL);
$up->set('bkh_type', 'project');
$up->set('bkh_outcome', 'success');
$up->set('bkh_slug', $slug);
$up->set('bkh_profile', 'site');
$up->set('bkh_destination', 'target');
$up->set('bkh_start_time', gmdate('Y-m-d H:i:s', $real_now - 6 * $D - 600));
$up->set('bkh_upload_time', gmdate('Y-m-d H:i:s', $real_now - 6 * $D));
$up->save();
harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $up->key);

$went  = $file('site-' . gmdate('Ymd_His', $real_now - 8 * $D) . '.tar.gz.enc', 8);
$stuck = $file('site-' . gmdate('Ymd_His', $real_now - 4 * $D) . '.tar.gz.enc', 4);
$dump  = $file('auto_pre_restore.sql.gz', 4);
$sweep_plan = array('slug' => $slug, 'profile' => 'site', 'destination' => 'target', 'keep_local' => 2,
	'output_dir' => $sweep_dir, 'base_dir' => $sweep_dir);
BackupRunner::sweep_local($sweep_plan);
check(!is_file($went), 'a backup file older than the newest off-site upload goes by age');
check(is_file($stuck), 'one written after it stays, whatever its age: it may be the only copy');
check(!is_file($dump), 'a pre-restore dump is not a backup and goes by age');

$never = $file('site-' . gmdate('Ymd_His', $real_now - 30 * $D) . '.tar.gz.enc', 30);
BackupRunner::sweep_local(array_merge($sweep_plan, array('slug' => 'safety-never-' . getmypid())));
check(is_file($never) && is_file($stuck), 'a plan that has never finished an upload sweeps no backup file');

// A database-only run uploading yesterday vouches for database files, never
// for a project archive that did not go.
$db_up = new BackupHistory(NULL);
$db_up->set('bkh_type', 'database');
$db_up->set('bkh_outcome', 'success');
$db_up->set('bkh_slug', $slug);
$db_up->set('bkh_profile', 'site');
$db_up->set('bkh_destination', 'target');
$db_up->set('bkh_start_time', gmdate('Y-m-d H:i:s', $real_now - $D - 600));
$db_up->set('bkh_upload_time', gmdate('Y-m-d H:i:s', $real_now - $D));
$db_up->save();
harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $db_up->key);
$old_dump = $file('db-' . gmdate('Ymd_His', $real_now - 3 * $D) . '.sql.gz.enc', 3);
BackupRunner::sweep_local($sweep_plan);
check(is_file($stuck), 'a newer database upload does not make an un-uploaded project archive sweepable');
check(!is_file($old_dump), 'a database file older than the newest database upload goes by age');

// ─────────────────────────────────────────────────────────────────────────
section('The broker records a verify only for a finished run');

$owner = make_user('Safety');
$tenant = new ServiceTenant(NULL);
$tenant->set('svt_usr_user_id', (int)$owner->key);
$tenant->set('svt_service', ServiceTenant::SERVICE_SHELF);
$tenant->set('svt_state', ServiceTenant::STATE_ACTIVE);
$tenant->set('svt_host', 'safety-' . $suffix . '.example');
$tenant->set('svt_slug', 'saf' . $suffix);
$tenant->save();
harness_register_row('svt_service_tenants', 'svt_service_tenant_id', $tenant->key);
$space = StorageSpace::open($target, StorageSpace::OWNER_TENANT, (int)$tenant->key, 't' . (int)$tenant->key);
harness_register_row('sps_storage_spaces', 'sps_storage_space_id', $space->key);
$run = new ShelfRun(NULL);
$run->set('svr_svt_service_tenant_id', (int)$tenant->key);
$run->set('svr_sps_storage_space_id', (int)$space->key);
$run->set('svr_chain', 'chain-20260101_000000');
$run->set('svr_base_key', $space->base() . 'site/');
$run->set('svr_state', ShelfRun::STATE_OPEN);
$run->save();
harness_register_row('svr_shelf_runs', 'svr_shelf_run_id', $run->key);
$why = '';
try { ShelfBroker::verifiedRun($tenant, (int)$run->key); } catch (ShelfBrokerException $e) { $why = $e->getMessage(); }
check(strpos($why, 'finished') !== false, 'an open run cannot be verified', $why);
$run->set('svr_state', ShelfRun::STATE_FINISHED);
$run->save();
$res = ShelfBroker::verifiedRun($tenant, (int)$run->key);
check(!empty($res['verified_time']) && (new ShelfRun($run->key, TRUE))->get('svr_verified_time') !== null, 'a finished one is stamped');

$gaps = IncidentSourceCustomerBackups::gaps($real_now + 10 * $D);
$label = 'safety-' . $suffix . '.example';
check(isset($gaps[$label]) && in_array('offsite', array_column($gaps[$label], 'kind'), true),
	'ten days on with no run finished since, the customer is named for the incident', json_encode($gaps[$label] ?? null));
$columns = DbConnector::get_instance()->get_db_link()->query("SELECT count(*) FROM information_schema.columns
	WHERE table_name = 'svt_service_tenants' AND column_name IN ('svt_backup_frequency', 'svt_verify_every_days')")->fetchColumn();
if ($columns < 2) {
	harness_skip('a weekly customer', 'the backup schedule columns are not in the database yet: run update_database');
} else {
	check(isset(IncidentSourceCustomerBackups::gaps($real_now + 5 * $D)[$label]), 'five days on, too, while its schedule is not known');
	$tenant->take_backup_schedule(array('backup_frequency' => 'weekly', 'verify_every_days' => 7));
	$tenant->save();
	check(!isset(IncidentSourceCustomerBackups::gaps($real_now + 5 * $D)[$label])
		&& isset(IncidentSourceCustomerBackups::gaps($real_now + 10 * $D)[$label]),
		'one that says it backs up weekly is not named after five days, and is after ten');
}

harness_finish();
