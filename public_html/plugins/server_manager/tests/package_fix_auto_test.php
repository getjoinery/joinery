<?php
/** @joinery-test
 * name: package_fix_auto
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * The automatic package fix runner (specs/package_fixes_automatic.md WP5, WP7,
 * WP9), with every collaborator standing in: the watch's state, the recipe
 * writer, the build, the channel issue, the machines' reports, the incidents
 * and the emails. Nothing reaches the network, the database or a build root.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/package_fix_auto_test.php
 *
 * @version 1.13 - a new fix and an earlier one that cannot go into one build: it stops, asks, and takes only that answer;
 *                 a built fix is built while the build on offer names it
 * @version 1.12 - withdrawing a build goes back to the one before it, its line and its recipe
 * @version 1.11 - only entries of the watch that name a package of ours and a CVE are worked on
 * @version 1.10 - named test sites: who holds the soak, who is left out, and the set issued again when the names change
 * @version 1.9 - the soak leaves out a machine that passes the fixes on (channel_role mirror)
 * @version 1.8 - a fix already in the release Ubuntu's build is on is in_ubuntu: no build, email, person or incident line,
 *                unless a machine is still on an older build of ours (reviewer2 B2)
 * @version 1.7 - a replaced withdrawal is read from the channel; a line the release's fixes do not carry was made automatically
 * @version 1.6 - a withdrawal a later build replaced is behind it (B8)
 * @version 1.5 - a fix in a release upstream has not put out waits for it (B7)
 * @version 1.4 - a stuck CVE the watch no longer asks for leaves the record
 * @version 1.3 - a Try again never ends on the withdrawn build
 * @version 1.2 - a stopped attempt is tried again when the advisory's commits change, and daily
 * @version 1.1 - one plain email per run, after the attempt; the soak waits for a machine the plane cannot reach
 *                whose own report says its site answers; a person's Try again of a withdrawn build
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$now = strtotime('2026-11-22 12:00:00 UTC');
$iso = function ($t) { return gmdate('Y-m-d\TH:i:s', $t); };
$watch = array(
	'checked_at' => $now,
	'sources' => array('php8.5' => array('checked_at' => $now, 'error' => '', 'driver' => 'PHP', 'unfixed' => array(
		'CVE-2026-115560' => array('status' => 'needs-triage', 'rating' => 'critical', 'rated_by' => 'PHP', 'upstream_fixed' => true,
			'fixed_in' => '8.5.13', 'advisory' => 'https://github.com/php/php-src/security/advisories/GHSA-658j-r8rw-q6mx', 'published' => $iso($now - 86400)),
	))),
	'drivers' => array('PHP' => array('error' => '', 'read_at' => $now, 'advisories' => array('CVE-2026-115560' => array('ids' => array('GHSA-658j-r8rw-q6mx'))))),
	'recipes' => array(), 'nodes' => array(),
);
$line = function ($v) {
	return array('source' => 'php8.5', 'version' => $v, 'ubuntu_base' => '8.5.4-0ubuntu1.6', 'archive' => 'joinery-fix-php8.5-' . $v . '-amd64.tar.xz',
		'sha256' => hash('sha256', $v), 'recipe_sha256' => str_repeat('c', 64), 'changelog_from' => 'php8.5-common', 'cves' => 'CVE-2026-115560');
};
$sent = array();
$issued = array();
$writes = array();
$channel = array();
$nodes = array();
$failing = array();
$opts = function (array $extra = array()) use (&$sent, &$issued, &$writes, &$channel, &$nodes, &$failing, $watch, $line) {
	return $extra + array(
		'role' => 'issuer', 'site' => '/nonexistent', 'save' => false, 'soak_hours' => 6, 'withdraw_requests' => array(), 'served_channel' => null,
		'test_sites' => array(), 'own_host' => 'publisher.example.com',
		'watch_state' => $watch, 'tree_lines' => array(), 'nodes' => $nodes,
		'failures' => function ($since) use (&$failing) { return $failing; },
		'channel_state' => $channel,
		'dispatch' => function ($signal, $payload) use (&$sent) { $sent[] = array($signal, $payload); },
		'write' => function ($source, $want) use (&$writes) { $writes[] = array($source, $want); return array('status' => 'written', 'failed' => array()); },
		'build' => function ($source) use ($line) { return $line('8.5.4-0ubuntu1.6+joinery2'); },
		'issue' => function ($lines, $withdrawn, $wide) use (&$issued, &$channel) {
			$serial = count($issued) + 1;
			$issued[] = array('lines' => $lines, 'withdrawn' => $withdrawn, 'wide' => $wide);
			$channel = array('serial' => $serial, 'set' => PackageFixChannel::setHash($lines, $withdrawn), 'wide' => $wide);
			return array('status' => 'issued', 'serial' => $serial, 'message' => 'issued ' . $serial);
		},
	);
};

section('Who issues: the box root_node names, holding the keys, and no other');
check(PackageFixAuto::roleFor(true, true, true) === 'issuer' && PackageFixAuto::roleFor(true, true, false) === 'issuer', 'the named box with the keys issues');
check(PackageFixAuto::roleFor(false, true, true) === 'mirror', 'a box with the keys that is not the named one mirrors, whatever its version says');
check(PackageFixAuto::roleFor(false, true, false) === 'none' && PackageFixAuto::roleFor(true, false, false) === 'none', 'keys alone, or the name alone, issue nothing');
check(PackageFixAuto::roleFor(true, false, true) === 'mirror', 'the named box without keys only mirrors');

section('Found and built: one email, after the build, issued to the test machines first');

$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array())));
$st = $r['state'];
check($r['status'] === 'success', 'the run succeeds', $r['message']);
check(count($sent) === 1 && $sent[0][0] === 'package_fix.news' && $sent[0][1]['kind'] === 'found'
	&& $sent[0][1]['title'] === 'Security fix ahead of Ubuntu: PHP 8.5 built, testing now (critical)', 'one email, its subject saying what came of it',
	json_encode($sent[0][1]['title'] ?? null));
check(strpos($sent[0][1]['body'], 'PHP 8.5: 1 new critical-rated security fix (CVE-2026-115560), fixed upstream in 8.5.13') !== false
	&& strpos($sent[0][1]['body'], 'Done automatically') !== false && strpos($sent[0][1]['body'], '(8.5.4-0ubuntu1.6+joinery2)') !== false
	&& strpos($sent[0][1]['body'], 'Nothing to do') !== false && strpos($sent[0][1]['body'], '6 hours') !== false
	&& strpos($sent[0][1]['body'], '- On the test servers now: PHP 8.5') !== false,
	'the body says what, where it is fixed, that it was built, what happens next and where things stand', $sent[0][1]['body']);
check(($writes[0][1]['CVE-2026-115560']['ids'] ?? null) === array('GHSA-658j-r8rw-q6mx') && ($writes[0][1]['CVE-2026-115560']['fixed_in'] ?? null) === '8.5.13',
	'the writer is given the fixed release and PHP\'s own id for the CVE', json_encode($writes));
check(count($issued) === 1 && $issued[0]['wide'] === false && isset($issued[0]['lines']['php8.5']),
	'a new fix is issued to the test machines first', json_encode(array_map(function ($i) { return $i['wide']; }, $issued)));
check(($st['soak']['sources'] ?? null) === array('php8.5' => '8.5.4-0ubuntu1.6+joinery2') && ($st['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'built',
	'its soak starts, and the attempt is recorded', json_encode($st['soak'] ?? null));

section('Run again: nothing repeated, the soak waits');

$r = PackageFixAuto::run($opts(array('now' => $now + 600, 'state' => $st)));
$st = $r['state'];
check(count($sent) === 1 && count($writes) === 1 && count($issued) === 1, 'no second email, no second build, no second issue');
check(strpos($r['message'], 'soaking serial 1') !== false, 'it says it is soaking', $r['message']);

section('Installed on the test machines, the hours passed: every machine');

$holder = function ($id, $name, $version, $at, array $extra = array()) {
	return array('id' => $id, 'name' => $name, 'reported_at' => $at, 'fixes' => array($extra + array('source' => 'php8.5', 'version' => $version, 'installed' => true,
		'handed_back' => null, 'ahead_of_build' => null, 'for_base' => false, 'source_refused' => false)));
};
$nodes = array($holder(7, 'wd5', '8.5.4-0ubuntu1.6+joinery2', $now + 3 * 3600));
$r = PackageFixAuto::run($opts(array('now' => $now + 3 * 3600, 'state' => $st)));
check(count($issued) === 1, 'before the soak hours are up, it waits', $r['message']);
$nodes = array($holder(7, 'wd5', '8.5.4-0ubuntu1.6+joinery2', $now + 7 * 3600));
$r = PackageFixAuto::run($opts(array('now' => $now + 7 * 3600, 'state' => $r['state'])));
check(count($issued) === 1, 'the hours count from the install (first seen at 3 h), not from the issue', $r['message']);
$nodes = array($holder(7, 'wd5', '8.5.4-0ubuntu1.6+joinery2', $now + 9 * 3600));
$r = PackageFixAuto::run($opts(array('now' => $now + 9 * 3600, 'state' => $r['state'])));
$st = $r['state'];
check(count($issued) === 2 && $issued[1]['wide'] === true && $issued[1]['lines'] === $issued[0]['lines'], 'the same set goes to every machine');
check(end($sent)[0] === 'package_fix.rolled_out' && strpos(end($sent)[1]['title'], 'PHP 8.5 8.5.4-0ubuntu1.6+joinery2') !== false,
	'a bell notice says it rolled out', json_encode(end($sent)));
check(!isset($st['soak']), 'the soak is over');

section('A test machine fails after installing: withdrawn everywhere, a person told');

$sent = array(); $issued = array(); $writes = array(); $channel = array();
$nodes = array($holder(7, 'wd5', '8.5.4-0ubuntu1.6+joinery2', $now + 1800));
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array())));
$failing = array(7);
$r = PackageFixAuto::run($opts(array('now' => $now + 1800, 'state' => $r['state'])));
$st = $r['state'];
$needs = array_values(array_filter($sent, function ($s) { return ($s[1]['kind'] ?? '') === 'needs_person'; }));
check(($st['withdrawn']['php8.5'] ?? null) === array('8.5.4-0ubuntu1.6+joinery2') && !isset($st['automatic']['php8.5']),
	'the build is withdrawn and no longer offered', json_encode($st['withdrawn'] ?? null));
check(count($needs) === 1 && strpos($needs[0][1]['body'], 'wd5 failed after taking it') !== false
	&& $needs[0][1]['title'] === 'A person is needed: the PHP 8.5 security fix was pulled back'
	&& strpos($needs[0][1]['body'], 'press Try again for PHP 8.5') !== false, 'a person is told, naming the machine and what to do', json_encode($needs));
$r = PackageFixAuto::run($opts(array('now' => $now + 2400, 'state' => $st)));
check(end($issued)['wide'] === true && end($issued)['withdrawn'] === array('php8.5' => array('8.5.4-0ubuntu1.6+joinery2')),
	'the withdrawal goes to every machine at once', json_encode(end($issued)));
$failing = array();

section('The fix cannot be found: a person told once, never again for it');

$sent = array(); $issued = array(); $channel = array();
$fail_write = function ($source, $want) { return array('status' => 'failed', 'failed' => array('CVE-2026-115560' => 'no commit names it and upstream publishes no signed release')); };
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'write' => $fail_write)));
$needs = array_values(array_filter($sent, function ($s) { return ($s[1]['kind'] ?? '') === 'needs_person'; }));
check(count($sent) === 1 && count($needs) === 1, 'one email, not "found" and then "a person is needed"', json_encode(array_column($sent, 0)));
check(strpos($needs[0][1]['body'], 'Not done: we could not find upstream\'s exact fix.') !== false
	&& strpos($needs[0][1]['body'], 'no commit names it') === false
	&& strpos($needs[0][1]['body'], 'What to do: ask a Claude session "build the package fix for php8.5, CVE-2026-115560"') !== false
	&& strpos($needs[0][1]['body'], '- Waiting for a person: PHP 8.5 (1 fix)') !== false
	&& $needs[0][1]['title'] === 'Security fix ahead of Ubuntu: a person is needed for PHP 8.5 (critical)',
	'the reason in plain words, the raw detail left to the page, what to do', json_encode($needs));
check(($r['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'needs_person', 'the attempt is recorded as needing a person');
$r = PackageFixAuto::run($opts(array('now' => $now + 600, 'state' => $r['state'], 'write' => $fail_write)));
check(count($sent) === 1, 'a rerun tells nobody again', json_encode(array_column($sent, 0)));

section('A person withdraws a build: to every machine at once');

$sent = array(); $issued = array(); $channel = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'tree_lines' => array('php8.5' => $line('8.5.4-0ubuntu1.6+joinery1')),
	'watch_state' => array(), 'withdraw_requests' => array('php8.5' => '8.5.4-0ubuntu1.6+joinery1'))));
check(count($issued) === 1 && $issued[0]['wide'] === true && $issued[0]['lines'] === array()
	&& $issued[0]['withdrawn'] === array('php8.5' => array('8.5.4-0ubuntu1.6+joinery1')), 'issued wide, the build gone and withdrawn', json_encode($issued));

section('Pure helpers');

check(PackageFixAuto::changedLines(array('a' => $line('1+joinery1')), array('a' => $line('1+joinery1'), 'b' => $line('2+joinery1')))
	=== array('b' => '2+joinery1'), 'changedLines names only what is new or changed');
check(PackageFixAuto::maxRevision(array('automatic' => array('php8.5' => $line('x+joinery3')), 'withdrawn' => array('php8.5' => array('x+joinery5'))), 'php8.5') === 5,
	'the next revision goes above every one used, withdrawn ones included');
check(PackageFixAuto::run(array('role' => 'none'))['status'] === 'success', 'a site that neither logs nor serves releases does nothing');

section('reviewer2 B1: a run that stops keeps what it did');

$sent = array(); $issued = array(); $channel = array();
$broken_issue = function () { return array('status' => 'failed', 'message' => 'the log could not be reached'); };
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'issue' => $broken_issue)));
$r = PackageFixAuto::run($opts(array('now' => $now + 600, 'state' => $r['state'], 'issue' => $broken_issue)));
check($r['status'] === 'error' && count(array_filter($sent, function ($x) { return ($x[1]['kind'] ?? '') === 'found'; })) === 1,
	'two stopped runs send one "found" email, not two', json_encode(array_column($sent, 0)));
check(isset($r['state']['attempts']['php8.5 CVE-2026-115560']) && isset($r['state']['automatic']['php8.5']), 'and keep the attempt and the build');
$r = PackageFixAuto::run($opts(array('now' => $now + 1200, 'state' => $r['state'], 'issue' => $broken_issue,
	'tree_lines' => array('openssl' => $line('8.5.4-0ubuntu1.6+joinery1') + array()), 'withdraw_requests' => array('php8.5' => '8.5.4-0ubuntu1.6+joinery2'))));
check(($r['state']['withdrawn']['php8.5'] ?? null) === array('8.5.4-0ubuntu1.6+joinery2'), 'a Withdraw taken in a run that then stops is kept', json_encode($r['state']['withdrawn'] ?? null));

section('reviewer2 B2, B3, B9: what holds the soak');

$sent = array(); $issued = array(); $channel = array(); $failing = array();
$v2 = '8.5.4-0ubuntu1.6+joinery2';
$nodes = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array())));
$nodes = array($holder(7, 'wd5', $v2, $now + 600), $holder(8, 'docker-host', $v2, $now + 600, array('installed' => false, 'for_base' => true)),
	$holder(9, 'old', $v2, $now + 600, array('installed' => false, 'handed_back' => '8.5.4-0ubuntu1.7')));
$r = PackageFixAuto::run($opts(array('now' => $now + 600, 'state' => $r['state'])));
$nodes = array($holder(7, 'wd5', $v2, $now + 4 * 3600));
$r = PackageFixAuto::run($opts(array('now' => $now + 7 * 3600, 'state' => $r['state'])));
check(count($issued) === 1 && strpos($r['message'], 'soaking') !== false, 'a holder silent for over two hours does not count as healthy (B2)', $r['message']);
$nodes = array($holder(7, 'wd5', $v2, $now + 7 * 3600), $holder(8, 'docker-host', $v2, $now + 7 * 3600, array('installed' => false, 'for_base' => true)));
$r = PackageFixAuto::run($opts(array('now' => $now + 7 * 3600 + 60, 'state' => $r['state'])));
check(count($issued) === 2 && $issued[1]['wide'] === true, 'a container host taking it for its base never holds the soak (B3)', $r['message']);

$sent = array(); $issued = array(); $channel = array();
$nodes = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array())));
$nodes = array($holder(7, 'wd5', $v2, $now + 600), $holder(10, 'flaky', $v2, $now + 600, array('installed' => false, 'source_refused' => true, 'fetch_failed' => true)));
$r = PackageFixAuto::run($opts(array('now' => $now + 600, 'state' => $r['state'])));
$r = PackageFixAuto::run($opts(array('now' => $now + 1200, 'state' => $r['state'])));
check(empty($r['state']['withdrawn']), 'a download that failed is waiting, never a failure (B9)', json_encode($r['state']['withdrawn'] ?? null));
$nodes = array($holder(7, 'wd5', $v2, $now + 1800), $holder(10, 'flaky', $v2, $now + 1800, array('installed' => false, 'source_refused' => true)));
$r = PackageFixAuto::run($opts(array('now' => $now + 1800, 'state' => $r['state'])));
check(empty($r['state']['withdrawn']), 'apt refusing the source once is not yet a failure');
$r = PackageFixAuto::run($opts(array('now' => $now + 2400, 'state' => $r['state'])));
check(empty($r['state']['withdrawn']), 'the same report read again by a later run is not a second refusal (reviewer2 B22)');
$nodes = array($holder(7, 'wd5', $v2, $now + 5400), $holder(10, 'flaky', $v2, $now + 5400, array('installed' => false, 'source_refused' => true)));
$r = PackageFixAuto::run($opts(array('now' => $now + 5400, 'state' => $r['state'])));
check(($r['state']['withdrawn']['php8.5'] ?? null) === array($v2), 'refused in two reports in a row: withdrawn');
$sent = array(); $issued = array(); $channel = array();
$nodes = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array())));
$nodes = array($holder(7, 'wd5', $v2, $now + 13 * 3600), $holder(11, 'lagging', '8.5.4-0ubuntu1.6+joinery1', $now + 13 * 3600, array('installed' => false)));
$r = PackageFixAuto::run($opts(array('now' => $now + 13 * 3600, 'state' => $r['state'])));
$needs = array_values(array_filter($sent, function ($x) { return ($x[1]['kind'] ?? '') === 'needs_person'; }));
check(count($needs) === 1 && strpos($needs[0][1]['body'], 'waiting: lagging') !== false,
	'held by some but still waited for past twice the soak: a person is told (B3)', json_encode($needs));

section('reviewer2 B4: a withdrawal goes to every machine while another fix soaks');

$sent = array(); $issued = array(); $channel = array(); $nodes = array();
$ossl = array('source' => 'openssl', 'version' => '3.5.5-1ubuntu3.7+joinery1', 'ubuntu_base' => '3.5.5-1ubuntu3.7', 'archive' => 'joinery-fix-openssl-3.5.5-1ubuntu3.7+joinery1-amd64.tar.xz',
	'sha256' => str_repeat('d', 64), 'recipe_sha256' => str_repeat('c', 64), 'changelog_from' => 'libssl3t64', 'cves' => 'CVE-2026-1000');
$st = array('wide_lines' => array('openssl' => $ossl), 'wide_withdrawn' => array());
$channel = array('set' => PackageFixChannel::setHash(array('openssl' => $ossl), array()));
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => $st, 'tree_lines' => array('openssl' => $ossl))));
check(count($issued) === 1 && $issued[0]['wide'] === false && isset($r['state']['soak']['sources']['php8.5']), 'php soaks on the test machines');
$r = PackageFixAuto::run($opts(array('now' => $now + 600, 'state' => $r['state'], 'tree_lines' => array('openssl' => $ossl),
	'withdraw_requests' => array('openssl' => '3.5.5-1ubuntu3.7+joinery1'))));
check(count($issued) >= 2 && $issued[1]['wide'] === true && $issued[1]['lines'] === array()
	&& $issued[1]['withdrawn'] === array('openssl' => array('3.5.5-1ubuntu3.7+joinery1')),
	'the withdrawal is issued to every machine at once, without the soaking fix', json_encode(array_slice($issued, 1)));
check(isset($r['state']['soak']['sources']['php8.5']) && end($issued)['wide'] === false, 'and the soaking fix keeps soaking on the test machines');

section('reviewer2 re-review B21, B23, B25-B28');

// B21: a failed build puts the shipped recipe back.
$auto = harness_scratch_dir('pfa_auto');
@mkdir($auto . '/php8.5/patches', 0755, true);
file_put_contents($auto . '/php8.5/RECIPE', "revision=1 (shipped, carries CVE-A)\n");
$sent = array(); $issued = array(); $channel = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'auto_dir' => $auto,
	'write' => function () use ($auto) { file_put_contents($auto . '/php8.5/RECIPE', "revision=2 (A and B)\n"); return array('status' => 'written', 'dir' => $auto . '/php8.5', 'failed' => array()); },
	'build' => function () { throw new Exception('tests failed'); })));
check(trim((string)@file_get_contents($auto . '/php8.5/RECIPE')) === 'revision=1 (shipped, carries CVE-A)' && !is_dir($auto . '/.php8.5.prev'),
	'a build that fails puts the previous automatic recipe back', (string)@file_get_contents($auto . '/php8.5/RECIPE'));

// A build the machine ends takes the run with it and leaves no record: the
// note of the build in hand is what the next run counts (publishing box,
// 2026-12-18: PHP 8.5 begun six times in 21 hours).
section('A build ended before it finished');
$note = harness_scratch_dir('pfa_note') . '/auto-building.json';
$seen = null;
$sent = array(); $issued = array(); $channel = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'building_file' => $note,
	'build' => function ($source) use ($line, $note, &$seen) { $seen = json_decode((string)@file_get_contents($note), true); return $line('8.5.4-0ubuntu1.6+joinery2'); })));
check(($seen['source'] ?? '') === 'php8.5' && ($seen['cut'] ?? null) === 0 && ($seen['started'] ?? 0) === $now && !is_file($note),
	'the build in hand is noted while it runs and the note is gone when it ends', json_encode($seen));
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'building_file' => $note,
	'build' => function () { throw new Exception('tests failed'); })));
check(!is_file($note) && empty($r['state']['cut_short']), 'a build that fails ended too: no note, nothing counted', json_encode($r['state']['cut_short'] ?? null));
// The run died with its build: the note is all that is left, the state is as it was.
file_put_contents($note, json_encode(array('source' => 'php8.5', 'cves' => array('CVE-2026-115560'), 'started' => $now - 12600, 'cut' => 0)));
$built = 0; $seen = null; $sent = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'building_file' => $note,
	'build' => function () use (&$built, &$seen, $note) { $built++; $seen = json_decode((string)@file_get_contents($note), true); throw new Error('stand-in: the run dies here'); })));
check($built === 1 && ($seen['cut'] ?? null) === 1 && strpos($r['message'], 'its last build was ended before it finished') !== false,
	'cut short once: it is said, the build is tried once more, and the note carries the count', $r['message'] . ' ' . json_encode($seen));
file_put_contents($note, json_encode(array('source' => 'php8.5', 'cves' => array('CVE-2026-115560'), 'started' => $now - 12600, 'cut' => 1)));
$built = 0; $sent = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'building_file' => $note,
	'build' => function () use (&$built) { $built++; return array(); })));
$a = $r['state']['attempts']['php8.5 CVE-2026-115560'] ?? array();
$mail = '';
foreach ($sent as $m) { if ($m[0] === PackageFixAuto::SIGNAL_NEWS) { $mail = json_encode($m[1]); } }
check($built === 0 && ($a['status'] ?? '') === 'needs_person' && ($a['step'] ?? '') === 'building and testing it'
	&& strpos((string)($a['reason'] ?? ''), 'ended before it finished, 2 times running') !== false && !is_file($note),
	'cut short twice running: nothing is built, and it stops for a person with the reason', json_encode($a));
check(strpos($mail, 'most likely it ran out of memory') !== false, 'the person is told in plain words', $mail);
check(($r['state']['cut_short']['php8.5']['count'] ?? null) === PackageFixAuto::CUT_SHORT_LIMIT - 1,
	'the next try gets one build, not two', json_encode($r['state']['cut_short'] ?? null));
$built = 0;
$r2 = PackageFixAuto::run($opts(array('now' => $now + 60, 'state' => $r['state'], 'building_file' => $note,
	'build' => function () use (&$built) { $built++; return array(); })));
check($built === 0, 'a stopped build is not begun again by the next run', (string)$built);
// A new day does not begin it again; a change to its other inputs does, once.
$day = function ($d, $rest = 'same') { return function ($source, $dated = true) use ($d, $rest) { return $rest . ($dated ? ' ' . $d : ''); }; };
file_put_contents($note, json_encode(array('source' => 'php8.5', 'cves' => array('CVE-2026-115560'), 'started' => $now - 12600, 'cut' => 1)));
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'building_file' => $note, 'retry_inputs' => $day('mon'))));
$built = 0;
$r2 = PackageFixAuto::run($opts(array('now' => $now + 86400, 'state' => $r['state'], 'building_file' => $note, 'retry_inputs' => $day('tue'),
	'build' => function () use (&$built) { $built++; return array(); })));
check($built === 0, 'a build the machine ended is not begun again because the day changed', (string)$built);
$r3 = PackageFixAuto::run($opts(array('now' => $now + 86400, 'state' => $r2['state'], 'building_file' => $note, 'retry_inputs' => $day('tue', 'new advisory'),
	'build' => function () use (&$built, $line) { $built++; return $line('8.5.4-0ubuntu1.6+joinery2'); })));
check($built === 1 && ($r3['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'built' && empty($r3['state']['cut_short']),
	'it is begun again when its other inputs change, and a build that ends clears the count', json_encode($r3['state']['attempts'] ?? null));
$r4 = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'retry_inputs' => $day('mon'), 'build' => function () { throw new Exception('tests failed'); })));
$built = 0;
PackageFixAuto::run($opts(array('now' => $now + 86400, 'state' => $r4['state'], 'retry_inputs' => $day('tue'), 'build' => function () use (&$built) { $built++; throw new Exception('tests failed'); })));
check($built === 1, 'an ordinary stopped build is still tried again on a new day', (string)$built);
file_put_contents($note, '{"source":"../etc","cut":5}');
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'building_file' => $note)));
check(empty($r['state']['cut_short']) && ($r['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'built',
	'a note that names no package is dropped', json_encode($r['state']['cut_short'] ?? null));

// B23: the served set predates this tree's release: issued again.
$sent = array(); $issued = array();
$ossl = array('source' => 'openssl', 'version' => '3.5.5-1ubuntu3.7+joinery1', 'ubuntu_base' => '3.5.5-1ubuntu3.7', 'archive' => 'joinery-fix-openssl-3.5.5-1ubuntu3.7+joinery1-amd64.tar.xz',
	'sha256' => str_repeat('d', 64), 'recipe_sha256' => str_repeat('c', 64), 'changelog_from' => 'libssl3t64', 'cves' => 'CVE-2026-1000');
$channel = array('set' => PackageFixChannel::setHash(array('openssl' => $ossl), array()));
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array('wide_lines' => array('openssl' => $ossl), 'wide_withdrawn' => array()),
	'watch_state' => array(), 'tree_lines' => array('openssl' => $ossl), 'release' => '0.8.700',
	'served_channel' => array('serial' => 5, 'release' => '0.8.641', 'wide' => true, 'lines' => array('openssl' => $ossl), 'withdrawn' => array()))));
check(count($issued) === 1 && $issued[0]['wide'] === true, 'the same set is issued again, to every machine', json_encode(count($issued)));

// The test-first set is current but the copy mirrors pass on is not (live, dev, 0.8.647).
$sent = array(); $issued = array();
$channel = array('set' => 'soaking-set');
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array('wide_lines' => array('openssl' => $ossl), 'wide_withdrawn' => array()),
	'watch_state' => array(), 'tree_lines' => array('openssl' => $ossl), 'release' => '0.8.647',
	'served_channel' => array('serial' => 5, 'release' => '0.8.647', 'wide' => false, 'lines' => array('openssl' => $ossl), 'withdrawn' => array()),
	'served_wide' => array('serial' => 3, 'release' => '0.8.645', 'wide' => true, 'lines' => array('openssl' => $ossl), 'withdrawn' => array()))));
check(count($issued) >= 1 && $issued[0]['wide'] === true, 'the set every machine has is issued again for the new release', json_encode(array_column($issued, 'wide')));

// The web user can write an old release into what is served: with root's record
// saying the set is current, nothing is issued again.
$sent = array(); $issued = array();
$channel = array('set' => PackageFixChannel::setHash(array('openssl' => $ossl), array()), 'release' => '0.8.700', 'test_sites' => array(),
	'last_wide' => array('release' => '0.8.700', 'test_sites' => array()));
$written = array('serial' => 5, 'release' => '0.0.1', 'wide' => true, 'test_sites' => array('x.example.com'), 'lines' => array('openssl' => $ossl), 'withdrawn' => array());
$again = array('now' => $now, 'state' => array('wide_lines' => array('openssl' => $ossl), 'wide_withdrawn' => array()),
	'watch_state' => array(), 'tree_lines' => array('openssl' => $ossl), 'release' => '0.8.700', 'served_channel' => $written, 'served_wide' => $written);
$r = PackageFixAuto::run($opts($again));
check($issued === array(), 'an old release written into the served set has nothing issued again', $r['message']);
$channel['last_wide']['release'] = '0.8.699';
$r = PackageFixAuto::run($opts($again));
check(count($issued) === 1 && $issued[0]['wide'] === true, 'one in root\'s record does', $r['message']);

// B25: a run that stops before taking Withdraws leaves them for the next one.
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'tree_lines' => null, 'withdraw_requests' => array('php8.5' => 'x+joinery1'))));
check($r['status'] === 'error' && strpos($r['message'], 'not whole') !== false, 'a tree whose ACTIVE is not whole stops the run before any Withdraw is taken, so none is cleared', $r['message']);

// B26: an email that fails never loses the record.
$sent = array(); $issued = array(); $channel = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'dispatch' => function () { throw new Exception('mail down'); })));
check($r['status'] === 'success' && isset($r['state']['automatic']['php8.5']) && isset($r['state']['notified']['found php8.5 CVE-2026-115560'])
	&& strpos($r['message'], 'could not send') !== false, 'the build and the "told" mark are kept, and the failure said', $r['message']);

// B17: the soak starts when the set is sent, not when the run that built the fix began.
$sent = array(); $issued = array(); $channel = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'clock' => function () use ($now) { return $now + 12600; })));
check((int)($r['state']['soak']['started'] ?? 0) === $now + 12600, 'a soak is dated when its set is sent, after the build', json_encode($r['state']['soak']['started'] ?? null));

// B27: a test machine that has not taken the soaking set is waited for.
$sent = array(); $issued = array(); $channel = array();
$nodes = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array())));
$serial = (int)$r['state']['soak']['serial'];
$nodes = array($holder(7, 'wd5', $v2, $now + 7 * 3600) + array('channel' => $serial),
	array('id' => 12, 'name' => 'behind', 'reported_at' => $now + 7 * 3600, 'channel' => $serial - 1, 'fixes' => array()));
$r = PackageFixAuto::run($opts(array('now' => $now + 7 * 3600, 'state' => $r['state'])));
check(count($issued) === 1, 'one holder and the hours are not enough while another test machine has not taken the set', $r['message']);
// A machine silent a day that holds none of the builds (a deleted test box
// whose node record was left: wh on dev, 2026-12-02) is out of the soak.
$soaking = $r['state'];
$nodes = array($holder(7, 'wd5', $v2, $now + 14 * 3600) + array('channel' => $serial),
	array('id' => 13, 'name' => 'gone', 'reported_at' => $now - 2 * 86400, 'channel' => $serial - 1, 'fixes' => array()));
$r = PackageFixAuto::run($opts(array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 2 && strpos($r['message'], 'gone is left out of the soak') !== false,
	'  one silent a day that holds no build is left out, said, and the set goes to every machine', $r['message']);
$issued = array_slice($issued, 0, 1);
$nodes = array($holder(7, 'wd5', $v2, $now + 14 * 3600) + array('channel' => $serial),
	$holder(14, 'quiet', $v2, $now - 2 * 86400) + array('channel' => $serial));
$r = PackageFixAuto::run($opts(array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 1, '  one that holds a build and went quiet is still waited for', $r['message']);
// A managed machine that takes only its own served copy of the fixes (getjoinery
// on dev's dashboard: it passes releases on, or holds a signing key of its own)
// reports the older serial for good, and is out of the soak, not waited for.
$issued = array_slice($issued, 0, 1);
$nodes = array($holder(7, 'wd5', $v2, $now + 14 * 3600) + array('channel' => $serial),
	array('id' => 15, 'name' => 'passeson', 'reported_at' => $now + 14 * 3600, 'channel' => $serial - 1, 'channel_role' => 'mirror', 'fixes' => array()));
$r = PackageFixAuto::run($opts(array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 2 && strpos($r['message'], 'passeson is left out of the soak') !== false,
	'  one that passes the fixes on is left out, said, and the set goes to every machine', $r['message']);
$issued = array_slice($issued, 0, 1);
$nodes = array($holder(7, 'wd5', $v2, $now + 14 * 3600) + array('channel' => $serial),
	array('id' => 16, 'name' => 'keyholder', 'reported_at' => $now + 14 * 3600, 'channel' => $serial - 1, 'channel_role' => 'issuer', 'fixes' => array()));
$r = PackageFixAuto::run($opts(array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 2 && strpos($r['message'], 'keyholder is left out of the soak') !== false,
	'  so is another box that holds a signing key', $r['message']);
$issued = array_slice($issued, 0, 1);
$nodes = array($holder(7, 'wd5', $v2, $now + 14 * 3600) + array('channel' => $serial),
	array('id' => 17, 'name' => 'ownbox', 'reported_at' => $now + 14 * 3600, 'channel' => $serial - 1, 'channel_role' => 'issuer', 'own' => true, 'fixes' => array()));
$r = PackageFixAuto::run($opts(array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 1, '  this management node\'s own machine is not left out: it is waited for like any test machine', $r['message']);
$issued = array_slice($issued, 0, 1);
$nodes = array(array('id' => 15, 'name' => 'passeson', 'reported_at' => $now + 14 * 3600, 'channel' => $serial - 1, 'channel_role' => 'mirror', 'fixes' => array()));
$r = PackageFixAuto::run($opts(array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 1, '  with no machine holding the build, nothing goes to every machine', $r['message']);
// Test sites named (the publisher is a box no fix should be tried on): the
// named site is in the soak though it passes the fixes on, and this
// management node's own machine is out.
$named = array('test_sites' => array('dev.example.com'));
$ownbox = array('id' => 17, 'name' => 'ownbox', 'reported_at' => $now + 14 * 3600, 'channel' => $serial - 1, 'channel_role' => 'issuer', 'own' => true, 'fixes' => array());
$issued = array_slice($issued, 0, 1);
$nodes = array($holder(7, 'devsite', $v2, $now + 14 * 3600) + array('channel' => $serial, 'channel_role' => 'mirror', 'host' => 'https://dev.example.com/'), $ownbox);
$r = PackageFixAuto::run($opts($named + array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 2 && $issued[1]['wide'] === true && strpos($r['message'], 'ownbox is left out of the soak') !== false
	&& strpos($r['message'], 'devsite is left out') === false,
	'  with a test site named, its machine holds the soak and this node\'s own machine is left out', $r['message']);
$issued = array_slice($issued, 0, 1);
$failing = array(7);
$r = PackageFixAuto::run($opts($named + array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 1 && isset($r['state']['withdrawn']['php8.5']), '  a failure on the named site pulls the build back', $r['message']);
$failing = array();
$issued = array_slice($issued, 0, 1);
$nodes = array($holder(7, 'devsite', $v2, $now + 14 * 3600) + array('channel' => $serial - 1, 'channel_role' => 'mirror', 'host' => 'dev.example.com'), $ownbox);
$r = PackageFixAuto::run($opts($named + array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 1, '  a named site that has not taken the set yet is waited for', $r['message']);
$issued = array_slice($issued, 0, 1);
$nodes = array($holder(7, 'wd5', $v2, $now + 14 * 3600) + array('channel' => $serial), $ownbox);
$r = PackageFixAuto::run($opts($named + array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 1 && strpos($r['message'], 'dev.example.com (named as a test site; no server on this dashboard reports as it)') !== false,
	'  a named site no server here reports as is waited for, and said: nothing goes to every machine untried', $r['message']);
$issued = array_slice($issued, 0, 1);
$nodes = array($holder(7, 'devsite', $v2, $now + 14 * 3600) + array('channel' => $serial, 'channel_role' => 'mirror', 'host' => 'dev.example.com'),
	array('id' => 15, 'name' => 'passeson', 'reported_at' => $now + 14 * 3600, 'channel' => $serial - 1, 'channel_role' => 'mirror', 'host' => 'other.example.com', 'fixes' => array()));
$r = PackageFixAuto::run($opts($named + array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 2 && strpos($r['message'], 'passeson is left out of the soak') !== false,
	'  a site that passes the fixes on and is not named is still left out', $r['message']);
// A named site that went quiet is waited for, and said to be quiet, not missing.
$issued = array_slice($issued, 0, 1);
$nodes = array($holder(7, 'wd5', $v2, $now + 14 * 3600) + array('channel' => $serial),
	array('id' => 19, 'name' => 'devsite', 'reported_at' => $now - 2 * 86400, 'channel' => $serial - 1, 'channel_role' => 'mirror', 'host' => 'dev.example.com', 'fixes' => array()));
$r = PackageFixAuto::run($opts($named + array('now' => $now + 14 * 3600, 'state' => $soaking)));
check(count($issued) === 1 && strpos($r['message'], 'devsite (named as a test site; it has not reported in a day)') !== false
	&& strpos($r['message'], 'devsite is left out') === false,
	'  a named site with no report in a day is waited for and said to be quiet, never left out', $r['message']);
// The publisher never names itself: its machine is the one that waits.
$issued = array_slice($issued, 0, 1);
$r = PackageFixAuto::run($opts(array('test_sites' => array('publisher.example.com'), 'now' => $now + 14 * 3600, 'state' => $soaking)));
check($r['status'] === 'error' && count($issued) === 1 && strpos($r['message'], 'names it as a test site') !== false,
	'  a list that names the publisher itself stops the run, saying why, and nothing is issued', $r['message']);
// The names travel in the signed set: served under other names, it is issued again.
$kept = array($sent, $issued, $channel);
$sent = array(); $issued = array();
$channel = array('set' => PackageFixChannel::setHash(array('openssl' => $ossl), array()));
$base = array('now' => $now, 'state' => array('wide_lines' => array('openssl' => $ossl), 'wide_withdrawn' => array()),
	'watch_state' => array(), 'tree_lines' => array('openssl' => $ossl), 'release' => '0.8.700');
$served_as = function (array $names) use ($ossl) {
	return array('serial' => 5, 'release' => '0.8.700', 'wide' => true, 'test_sites' => $names, 'lines' => array('openssl' => $ossl), 'withdrawn' => array());
};
$r = PackageFixAuto::run($opts($named + $base + array('served_channel' => $served_as(array()), 'served_wide' => $served_as(array()))));
check(count($issued) === 1 && $issued[0]['wide'] === true, '  a test site newly named: the set every machine has is issued again, carrying the name', $r['message']);
$issued = array();
$channel = array('set' => PackageFixChannel::setHash(array('openssl' => $ossl), array()));
$r = PackageFixAuto::run($opts($named + $base + array('served_channel' => $served_as(array('dev.example.com')), 'served_wide' => $served_as(array('dev.example.com')))));
check(count($issued) === 0, '  served under the same names: nothing is issued', $r['message']);
$issued = array();
$channel = array('set' => PackageFixChannel::setHash(array('openssl' => $ossl), array()));
$r = PackageFixAuto::run($opts($base + array('served_channel' => $served_as(array('dev.example.com')), 'served_wide' => $served_as(array('dev.example.com')))));
check(count($issued) === 1, '  the name taken away: issued again without it', $r['message']);
list($sent, $issued, $channel) = $kept;
$r['state'] = $soaking;

// B28: a set issued again during a soak keeps the soak's start.
$started = (int)$r['state']['soak']['started'];
$tree2 = array('openssl' => $ossl);
$r = PackageFixAuto::run($opts(array('now' => $now + 8 * 3600, 'state' => $r['state'], 'tree_lines' => $tree2)));
check(isset($r['state']['soak']['sources']['php8.5']) && (int)$r['state']['soak']['started'] === $started,
	'php keeps soaking from when it started', json_encode($r['state']['soak'] ?? null));

section('A stop that needed a person is tried again only when its inputs change');

$sent = array(); $issued = array(); $channel = array();
$tries = 0;
$fail_once = function () use (&$tries) { $tries++; return array('status' => 'failed', 'failed' => array('CVE-2026-115560' => 'no key committed')); };
$keys = function () { return 'keys-v1'; };
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'write' => $fail_once, 'release' => '0.8.642', 'retry_inputs' => $keys)));
$r = PackageFixAuto::run($opts(array('now' => $now + 600, 'state' => $r['state'], 'write' => $fail_once, 'release' => '0.8.643', 'retry_inputs' => $keys)));
check($tries === 1, 'a new release with nothing else changed: not tried again (an hour-long build each release was wasted)', (string)$tries);
$r = PackageFixAuto::run($opts(array('now' => $now + 1200, 'state' => $r['state'], 'release' => '0.8.643', 'retry_inputs' => function () { return 'keys-v2'; })));
check(($r['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'built', 'its key file (or the upstream list) changed: tried again, and built this time',
	json_encode($r['state']['attempts'] ?? null));
check(count(array_filter($sent, function ($x) { return ($x[1]['kind'] ?? '') === 'needs_person'; })) === 1, 'and the person was told once');

$item = array(array('source' => 'openssl', 'cve' => 'CVE-2026-107494', 'fixed_in' => '3.5.10'));
$w_none = array('drivers' => array('OpenSSL' => array('advisories' => array('CVE-2026-107494' => array('ids' => array())))));
$w_commits = array('drivers' => array('OpenSSL' => array('advisories' => array('CVE-2026-107494' => array('ids' => array(), 'commits' => array('734c6cd7444bdbf589bfec917e47598c1b21ddd3'))))));
$ri = function ($w, $t) use ($item) { return PackageFixAuto::retryInputs('/nonexistent', 'openssl', array(), $item, $w, $t); };
check($ri($w_none, $now) === $ri($w_none, $now + 3600), 'the same advisory on the same day: the same inputs, not tried again');
check($ri($w_none, $now) !== $ri($w_commits, $now), 'the advisory now names the fix commits: tried again (live: OpenSSL on dev, 2026-11-24)');
check($ri($w_none, $now) !== $ri($w_none, $now + 86400), 'a new day: tried again, so a release tag published since is found');

section('Fixes of one package that could not go on are told in one email');

$sent = array(); $issued = array(); $channel = array();
$watch2 = $watch;
$watch2['sources']['php8.5']['unfixed']['CVE-2026-115561'] = $watch2['sources']['php8.5']['unfixed']['CVE-2026-115560'];
$watch2['sources']['php8.5']['unfixed']['CVE-2026-115562'] = $watch2['sources']['php8.5']['unfixed']['CVE-2026-115560'];
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'watch_state' => $watch2,
	'write' => function () { return array('status' => 'written', 'failed' => array('CVE-2026-115561' => 'does not apply', 'CVE-2026-115562' => 'does not apply')); })));
$needs = array_values(array_filter($sent, function ($x) { return ($x[1]['kind'] ?? '') === 'needs_person'; }));
check(count($sent) === 1 && count($needs) === 1
	&& strpos($needs[0][1]['body'], 'Not in this build: CVE-2026-115561, CVE-2026-115562. Upstream\'s fix does not fit Ubuntu\'s version of the code.') !== false
	&& $needs[0][1]['title'] === 'Security fix ahead of Ubuntu: PHP 8.5 built (1 fix, testing now), 2 need a person (critical)'
	&& strpos($needs[0][1]['body'], 'Done automatically') !== false && strpos($needs[0][1]['body'], '- Waiting for a person: PHP 8.5 (2 fixes)') !== false,
	'one email: what was built, and the two that were not, by name', json_encode(array_column(array_column($needs, 1), 'body')));
check(($r['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'built', 'and the one that went on is built');

section('A failed build on upstream\'s release says why the commits did not fit too');

$sent = array(); $issued = array(); $channel = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(),
	'write' => function () { return array('status' => 'written', 'fallback' => 'upstream_release', 'failed' => array('CVE-2026-115560' => 'upstream\'s fix does not apply cleanly to Ubuntu\'s 8.5.4-0ubuntu1.6: patch 1 failed: hunk 2')); },
	'build' => function () { throw new Exception('php8.5: the build exited 1: W: Download is performed unsandboxed as root | package fix build: Ubuntu\'s 0009-session_save_path.patch neither applies to upstream\'s 8.5.13 nor is in it already'); })));
$needs = array_values(array_filter($sent, function ($x) { return ($x[1]['kind'] ?? '') === 'needs_person'; }));
check(count($needs) === 1 && strpos($needs[0][1]['body'], 'Not done: upstream\'s fix does not fit Ubuntu\'s version of the code, and Ubuntu\'s own changes to the package do not fit upstream\'s fixed release.') !== false
	&& strpos($needs[0][1]['body'], 'unsandboxed') === false, 'both reasons, in plain words, in the one email; no build log', json_encode(array_column(array_column($needs, 1), 'body')));
$raw = (string)($r['state']['attempts']['php8.5 CVE-2026-115560']['reason'] ?? '');
check(strpos($raw, 'patch 1 failed: hunk 2') !== false && strpos($raw, '0009-session_save_path.patch') !== false, 'the raw detail is kept for the Fleet Security page', $raw);

section('reviewer2 B14: a person\'s recipe already carries it');

$sent = array(); $issued = array(); $channel = array();
$built = 0;
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(),
	'write' => function () use ($now) { return array('status' => 'unchanged', 'dir' => '/nonexistent/auto/php8.5', 'failed' => array()); },
	'build' => function () use (&$built) { $built++; throw new Exception('no recipe'); })));
check($built === 0 && ($r['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'carried'
	&& count(array_filter($sent, function ($x) { return ($x[1]['kind'] ?? '') === 'needs_person'; })) === 0,
	'nothing is built and nobody is told a person is needed', json_encode($r['state']['attempts'] ?? null));

$many = array();
for ($i = 1; $i <= 32; $i++) { $many[] = 'CVE-2026-1163' . sprintf('%02d', $i); }
$m = PackageFixAuto::newsMessage(array(), array('postgresql-18' => array('outcome' => 'built', 'cves' => $many, 'version' => '18.6-0ubuntu0.26.04.1+joinery3', 'left' => array())), array(), array(), 6);
check(strpos($m['body'], 'CVE-2026-116305 and 27 more') !== false && $m['title'] === 'Security fix ahead of Ubuntu: PostgreSQL 18 built, testing now',
	'32 fixes: five named and a count of the rest; the subject says it was built', $m['title'] . ' / ' . $m['body']);

section('Plain reasons, from what the runner saw on dev (2026-11-22, 11-23)');

$ossl_raw = "upstream's fix commits did not fit (CVE-2026-107494: no upstream commit between openssl-3.5.5 and openssl-3.5.9 names CVE-2026-107494), so upstream's fixed release was tried, and: openssl: the build exited 1: W: Download is performed unsandboxed as root | package fix build: Ubuntu's fips/crypto-Automatically-use.patch neither applies to upstream's 3.5.9 nor is in it already; a person reworks it for 3.5.9";
check(PackageFixAuto::plainReason('building and testing it', $ossl_raw)
	=== 'we could not find upstream\'s exact fix, and Ubuntu\'s own changes to the package do not fit upstream\'s fixed release', 'OpenSSL\'s stop');
check(PackageFixAuto::plainReason('finding the fix', 'CVE-2026-127178: no signing key is committed for postfix (fixes/upstream_keys/postfix.asc), so its release tag v3.10.14 cannot be checked')
	=== 'upstream\'s signing key is not on file yet, so its release could not be checked', 'a missing key');
check(PackageFixAuto::plainReason('finding the fix', 'CVE-2026-6460: upstream\'s fix does not apply cleanly to Ubuntu\'s 18.6: patch 35 failed: 1 out of 1 hunk FAILED')
	=== 'upstream\'s fix does not fit Ubuntu\'s version of the code', 'a patch that does not fit');
check(PackageFixAuto::plainReason('write', 'CVE-2026-1: the clone could not be fetched') === 'the clone could not be fetched', 'anything else: its first part, without the CVE id');

section('A site the plane cannot reach, whose machine says it answers: waited for, not failed');

$rep = function ($at, $apache = 'yes', $fpm = 'yes') { return json_encode(array('generated_at' => $at, 'answers' => array('apache2' => $apache, 'php-fpm' => $fpm, 'postgresql' => 'yes'))); };
$opened = $now;
check(PackageFixAuto::siteDownExcuse(false, $rep($now + 60), $opened) !== null, 'no answer at all, the machine\'s later report says its site answers: the plane\'s path');
check(PackageFixAuto::siteDownExcuse(true, $rep($now + 60), $opened) === null, 'the machine answered with an HTTP error: may be the build, counted');
check(PackageFixAuto::siteDownExcuse(null, $rep($now + 60), $opened) === null, 'not known whether it answered: counted');
check(PackageFixAuto::siteDownExcuse(false, $rep($now - 60), $opened) === null, 'its report predates the incident: counted');
check(PackageFixAuto::siteDownExcuse(false, $rep($now + 60, 'no'), $opened) === null, 'its own report says Apache does not answer: counted');
check(PackageFixAuto::siteDownExcuse(false, $rep($now + 60, 'yes', 'no'), $opened) === null, 'its own report says PHP does not answer: counted');
check(PackageFixAuto::siteDownExcuse('f', $rep($now + 60, 'yes', 'quiet'), $opened) !== null, 'the database\'s false, a quiet site: the plane\'s path');

$sent = array(); $issued = array(); $channel = array(); $nodes = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array())));
$nodes = array($holder(7, 'test_w21', $v2, $now + 1800));
$r = PackageFixAuto::run($opts(array('now' => $now + 1800, 'state' => $r['state'],
	'failures' => function () { return array('failing' => array(), 'unreachable' => array(7 => 'the plane cannot reach its site, but the machine says its site answers')); })));
check(empty($r['state']['withdrawn']) && strpos($r['message'], 'soaking') !== false, 'not withdrawn: the soak waits', $r['message']);
$nodes = array($holder(7, 'test_w21', $v2, $now + 7 * 3600));
$r = PackageFixAuto::run($opts(array('now' => $now + 7 * 3600, 'state' => $r['state'],
	'failures' => function () { return array('failing' => array(), 'unreachable' => array(7 => 'unreachable')); })));
check(count($issued) === 1, 'and is not promoted while that machine is waited for', json_encode(array_column($issued, 'wide')));
$nodes = array($holder(7, 'test_w21', $v2, $now + 13 * 3600));
$r = PackageFixAuto::run($opts(array('now' => $now + 13 * 3600, 'state' => $r['state'],
	'failures' => function () { return array('failing' => array(), 'unreachable' => array(7 => 'the plane cannot reach its site')); })));
$needs = array_values(array_filter($sent, function ($x) { return ($x[1]['kind'] ?? '') === 'needs_person'; }));
check(count($needs) === 1 && $needs[0][1]['title'] === 'A person is needed: the PHP 8.5 security fix is stuck on the test servers'
	&& strpos($needs[0][1]['body'], 'test_w21 (the plane cannot reach its site)') !== false, 'past twice the soak, a person is told why it waits', json_encode($needs));

section('A person\'s Try again builds a withdrawn fix afresh');

$sent = array(); $issued = array(); $channel = array(); $nodes = array();
$st = array('withdrawn' => array('php8.5' => array($v2)), 'wide_withdrawn' => array('php8.5' => array($v2)), 'wide_lines' => array(),
	'attempts' => array('php8.5 CVE-2026-115560' => array('status' => 'built', 'step' => 'build', 'reason' => 'built', 'at' => $now - 86400)),
	'notified' => array('found php8.5 CVE-2026-115560' => $now - 86400, 'needs_person php8.5 the test machines CVE-2026-115560' => $now - 80000));
$builds = 0;
$o3 = array('build' => function () use ($line, &$builds) { $builds++; return $line('8.5.4-0ubuntu1.6+joinery3'); });
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => $st) + $o3));
check($builds === 0 && count($sent) === 0, 'without it, a withdrawn build\'s fix is not tried again');
$r = PackageFixAuto::run($opts(array('now' => $now + 600, 'state' => $r['state'], 'retry_requests' => array('php8.5' => $v2)) + $o3));
check($builds === 1 && ($r['state']['automatic']['php8.5']['version'] ?? '') === '8.5.4-0ubuntu1.6+joinery3'
	&& end($issued)['wide'] === false && ($r['state']['withdrawn']['php8.5'] ?? null) === array($v2),
	'built again at the next revision, to the test machines first; the old one stays withdrawn', json_encode($r['state']['automatic'] ?? null));
check(count($sent) === 1 && strpos($sent[0][1]['body'], 'PHP 8.5: tried again (CVE-2026-115560).') !== false && strpos($sent[0][1]['body'], 'Done automatically') !== false,
	'one email says it was tried again and built', json_encode($sent));
$wrote = array();
$r3 = PackageFixAuto::run($opts(array('now' => $now + 600, 'state' => $st, 'retry_requests' => array('php8.5' => $v2),
	'build' => function () use ($line) { return $line('8.5.4-0ubuntu1.6+joinery2'); })));
check(!isset($r3['state']['automatic']['php8.5']) && ($r3['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'needs_person'
	&& strpos((string)($r3['state']['attempts']['php8.5 CVE-2026-115560']['reason'] ?? ''), 'already withdrawn') !== false,
	'a build that comes out as the withdrawn version is not counted as built', json_encode($r3['state']['attempts'] ?? null));
check(PackageFixAuto::withdrawnRevision($st, 'php8.5') === 2 && PackageFixAuto::withdrawnRevision($st, 'openssl') === 0, 'the highest withdrawn revision');
$sup = array('withdrawn' => array('php8.5' => array('x+joinery2')), 'lines' => array());
check(!PackageFixAuto::withdrawalSuperseded($sup, 'php8.5') && !PackageFixAuto::withdrawalSuperseded($sup, 'openssl'), 'a withdrawal with nothing offered above it is still shown');
check(!PackageFixAuto::withdrawalSuperseded(array('lines' => array('php8.5' => $line('x+joinery1'))) + $sup, 'php8.5'), 'an older build in the channel does not replace the withdrawal');
check(PackageFixAuto::withdrawalSuperseded(array('lines' => array('php8.5' => $line('x+joinery3'))) + $sup, 'php8.5'), 'a higher build in the channel replaces the withdrawal (a mirror reads the same)');
$tree = array('openssl' => $line('3.5.5-1ubuntu3.7+joinery1'));
check(!PackageFixAuto::madeAutomatically($tree, 'openssl', '3.5.5-1ubuntu3.7+joinery1') && PackageFixAuto::madeAutomatically($tree, 'openssl', '3.5.5-1ubuntu3.7+joinery2')
	&& PackageFixAuto::madeAutomatically($tree, 'postgresql-18', '18.6+joinery3') && PackageFixAuto::madeAutomatically(null, 'openssl', 'x'),
	'a line the release\'s own fixes carry was made by a person; any other by the runner');
$r2 = PackageFixAuto::run($opts(array('now' => $now + 1200, 'state' => $r['state'], 'retry_requests' => array('php8.5' => '8.5.4-0ubuntu1.6+joinery9')) + $o3));
check($builds === 1 && strpos($r2['message'], 'ignored a Try again') !== false, 'a Try again of a build that was never withdrawn is ignored', $r2['message']);

section('A person\'s Try again builds a stopped fix at once');

$sent = array(); $issued = array(); $channel = array(); $nodes = array();
$builds = 0;
$fail = true;
$o4 = array('build' => function () use ($line, &$builds, &$fail) {
	$builds++;
	if ($fail) { throw new PackageFixAutoStop('building and testing it', 'the build exited 1'); }
	return $line('8.5.4-0ubuntu1.6+joinery1');
});
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array()) + $o4));
$stuck = array_filter($r['state']['attempts'] ?? array(), function ($a) { return ($a['status'] ?? '') === 'needs_person'; });
check($builds === 1 && count($stuck) >= 1, 'a build that fails stops for a person', json_encode($r['state']['attempts'] ?? null));
$fail = false;
$r = PackageFixAuto::run($opts(array('now' => $now + 600, 'state' => $r['state']) + $o4));
check($builds === 1, 'and is not tried again the same day by itself');
$r = PackageFixAuto::run($opts(array('now' => $now + 1200, 'state' => $r['state'], 'retry_requests' => array('php8.5' => PackageFixAuto::RETRY_STOPPED)) + $o4));
check($builds === 2 && ($r['state']['automatic']['php8.5']['version'] ?? '') === '8.5.4-0ubuntu1.6+joinery1'
	&& strpos($r['message'], 'trying php8.5 again') !== false, 'a Try again builds it at once', $r['message']);
$r = PackageFixAuto::run($opts(array('now' => $now + 1800, 'state' => $r['state'], 'retry_requests' => array('php8.5' => PackageFixAuto::RETRY_STOPPED)) + $o4));
check($builds === 2 && strpos($r['message'], 'no build of it is waiting for a person') !== false, 'a Try again of a package with nothing stopped is ignored', $r['message']);


section('A stuck CVE the watch no longer asks for leaves the record');

$sent = array(); $issued = array(); $channel = array(); $nodes = array();
$st = array('attempts' => array(
	'imagemagick CVE-2026-116149' => array('status' => 'needs_person', 'step' => 'finding the fix', 'reason' => 'no commit names it', 'at' => $now - 3600),
	'php8.5 CVE-2026-115560' => array('status' => 'needs_person', 'step' => 'finding the fix', 'reason' => 'did not fit', 'at' => $now - 3600, 'inputs' => 'x'),
	'openssl CVE-2026-1' => array('status' => 'built', 'step' => 'build', 'reason' => 'built', 'at' => $now - 3600)),
	'notified' => array('found php8.5 CVE-2026-115560' => $now - 3600));
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => $st, 'build' => function () { throw new PackageFixAutoStop('building and testing it', 'still does not fit'); })));
check(!isset($r['state']['attempts']['imagemagick CVE-2026-116149']) && strpos($r['message'], 'dropped imagemagick CVE-2026-116149') !== false,
	'a needs-a-person CVE the watch does not list is dropped, and the run says so', $r['message']);
check(isset($r['state']['attempts']['php8.5 CVE-2026-115560']) && isset($r['state']['attempts']['openssl CVE-2026-1']),
	'one the watch still lists stays, and a built one is never dropped', json_encode(array_keys($r['state']['attempts'])));
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => $st, 'watch_state' => array())));
check(isset($r['state']['attempts']['imagemagick CVE-2026-116149']), 'with no watch state read, nothing is dropped');


section('A fix in a release upstream has not put out waits for it, and is built once it is out (B7)');

$sent = array(); $issued = array(); $channel = array(); $nodes = array();
$builds = 0;
$wait_write = function ($source, $want) { return array('status' => 'waiting', 'failed' => array('CVE-2026-115560' => "no tag php-8.5.13 for the fixed release 8.5.13"),
	'waiting' => array('CVE-2026-115560' => '8.5.13'), 'reason' => "php8.5's upstream fixes it in 8.5.13, which it has not released yet"); };
$count_build = function () use ($line, &$builds) { $builds++; return $line('8.5.4-0ubuntu1.6+joinery2'); };
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'write' => $wait_write, 'build' => $count_build)));
$a = $r['state']['attempts']['php8.5 CVE-2026-115560'] ?? array();
check(($a['status'] ?? '') === 'waiting_release' && ($a['release'] ?? '') === '8.5.13' && $builds === 0,
	'recorded as waiting for 8.5.13, with no build tried', json_encode($a));
$b = $sent[0][1] ?? array();
check(count($sent) === 1 && $b['kind'] === 'found' && strpos($b['title'], 'PHP 8.5 waits for upstream\'s 8.5.13') !== false
	&& strpos($b['body'], 'which upstream has not released yet. We build it automatically once it is out') !== false
	&& strpos($b['body'], 'Waiting for upstream\'s release, then built automatically: PHP 8.5 8.5.13 (1 fix)') !== false
	&& strpos($b['body'], 'a person') === false && strpos($b['body'], 'Waiting for a person') === false,
	'one email: waiting, nothing to do, never a person', json_encode($b));
$r2 = PackageFixAuto::run($opts(array('now' => $now + 86400, 'state' => $r['state'], 'write' => $wait_write, 'build' => $count_build)));
check(count($sent) === 1 && ($r2['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'waiting_release',
	'looked for again the next day, still waiting: no second email', json_encode($sent));
$r3 = PackageFixAuto::run($opts(array('now' => $now + 2 * 86400, 'state' => $r2['state'], 'build' => $count_build)));
check($builds === 1 && ($r3['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'built' && count($sent) === 2
	&& strpos($sent[1][1]['body'], 'Done automatically') !== false, 'once the release is out, it is built and an email says so', json_encode($r3['state']['attempts']));

section('A fix already in the release Ubuntu\'s build is on: nothing to build, no email, no person (postgresql-18 18.7)');

$sent = array(); $issued = array(); $channel = array(); $nodes = array();
$builds = 0;
$inub_write = function ($source, $want) { return array('status' => 'in_ubuntu', 'failed' => array(), 'waiting' => array(),
	'in_ubuntu' => array('CVE-2026-115560' => "upstream's 8.5.4, the release Ubuntu's build is on, already carries it (abcdef123456 Fix)"),
	'reason' => "Ubuntu's 8.5.4-0ubuntu1.6 already carries the fix asked for"); };
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'write' => $inub_write, 'build' => $count_build)));
$a = $r['state']['attempts']['php8.5 CVE-2026-115560'] ?? array();
check(($a['status'] ?? '') === 'in_ubuntu' && strpos($a['reason'] ?? '', 'already carries it (abcdef123456') !== false && $builds === 0,
	'recorded as in Ubuntu\'s build, with the commit, and nothing built', json_encode($a));
check($sent === array() && isset($r['state']['notified']['found php8.5 CVE-2026-115560']), 'no email, and never told later as found', json_encode($sent));
check(IncidentSourceFixAheadOfUbuntu::from_state($watch, $now, $r['state']['attempts']) === null, 'and the incident does not list it', '');
$r2 = PackageFixAuto::run($opts(array('now' => $now + 3600, 'state' => $r['state'], 'write' => $inub_write, 'build' => $count_build)));
check($sent === array() && ($r2['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'in_ubuntu', 'run again: still nothing said');
$stuck = array('attempts' => array('php8.5 CVE-2026-115560' => array('status' => 'needs_person', 'step' => 'finding the fix',
	'reason' => "php8.5's upstream has released nothing newer than 8.5.4 on its 8.5 line", 'at' => $now - 86400, 'inputs' => 'an older runner')));
$r3 = PackageFixAuto::run($opts(array('now' => $now, 'state' => $stuck, 'write' => $inub_write, 'build' => $count_build)));
check(($r3['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'in_ubuntu' && $sent === array(),
	'one an older runner left needing a person is looked at again, and no longer needs one', json_encode($r3['state']['attempts']));
$part_write = function ($source, $want) { return array('status' => 'failed', 'failed' => array('CVE-2026-115561' => 'no upstream commit names CVE-2026-115561'),
	'waiting' => array(), 'in_ubuntu' => array('CVE-2026-115560' => "upstream's 8.5.4 already carries it (abcdef123456 Fix)"), 'reason' => 'no upstream fix applies'); };
$watch2 = $watch;
$watch2['sources']['php8.5']['unfixed']['CVE-2026-115561'] = $watch['sources']['php8.5']['unfixed']['CVE-2026-115560'];
$r4 = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'watch_state' => $watch2, 'write' => $part_write, 'build' => $count_build)));
check(($r4['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'in_ubuntu'
	&& ($r4['state']['attempts']['php8.5 CVE-2026-115561']['status'] ?? '') === 'needs_person',
	'beside one that needs a person: each recorded as what it is', json_encode($r4['state']['attempts']));
$body = (string)($sent[0][1]['body'] ?? '');
check(count($sent) === 1 && strpos($body, 'CVE-2026-115561') !== false && strpos($body, 'CVE-2026-115560') === false,
	'the email names only the one a person is needed for', $body);

section('reviewer2 B2: in Ubuntu\'s build, but a machine is still on our older build, which lacks it');

$sent = array(); $issued = array(); $channel = array(); $nodes = array();
// A machine that read Ubuntu's newer build and kept ours ($lacks), or has not read it yet; reporting at $at.
$held_node = function ($handed_back, $lacks = true, $at = null) use ($now) { return array('name' => 'w1', 'reported_at' => $at ?? $now,
	'fixes' => array(array('source' => 'php8.5', 'version' => '8.5.4-0ubuntu1.6+joinery1', 'installed' => $handed_back === null, 'handed_back' => $handed_back,
		'ubuntu_lacks' => $handed_back === null && $lacks ? array('version' => '8.5.4-0ubuntu1.7', 'cves' => array('CVE-2026-100001')) : null, 'unreadable' => null))); };
$watch_held = $watch;
$watch_held['nodes'] = array($held_node(null));
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'watch_state' => $watch_held, 'write' => $inub_write, 'build' => $count_build)));
check(($r['state']['attempts']['php8.5 CVE-2026-115560']['status'] ?? '') === 'in_ubuntu', 'still recorded as in Ubuntu\'s build');
$b = $sent[0][1] ?? array();
check(count($sent) === 1 && ($b['kind'] ?? '') === 'needs_person' && strpos($b['body'] ?? '', 'Already in Ubuntu\'s own PHP 8.5: CVE-2026-115560. But 1 server (w1) still run') !== false,
	'one email: in Ubuntu\'s build, the server still on ours named', json_encode($b));
check(strpos($b['body'] ?? '', 'tried again') === false, 'it does not say anything was tried again (B7)', $b['body'] ?? '');
$inc = IncidentSourceFixAheadOfUbuntu::from_state($watch_held, $now, $r['state']['attempts']);
check($inc !== null && $inc['severity'] === IncidentRecord::SEVERITY_CRITICAL && strpos($inc['detail']['What happens'], 'servers still run our older build') !== false,
	'the incident still lists it, critical', json_encode($inc));
$r2 = PackageFixAuto::run($opts(array('now' => $now + 86400 * 2, 'state' => $r['state'], 'watch_state' => $watch_held, 'write' => $inub_write, 'build' => $count_build)));
check(count($sent) === 1, 'looked at again: not told twice', json_encode($sent));
$watch_back = $watch;
$watch_back['nodes'] = array($held_node('8.5.4-0ubuntu1.7'));
check(IncidentSourceFixAheadOfUbuntu::from_state($watch_back, $now, $r2['state']['attempts']) === null, 'handed back: settled, no incident');
// B5: a machine that has not read Ubuntu's newer build yet does within the hour: not news.
$sent = array();
$watch_unread = $watch;
$watch_unread['nodes'] = array($held_node(null, false));
$r5 = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'watch_state' => $watch_unread, 'write' => $inub_write, 'build' => $count_build)));
check($sent === array() && IncidentSourceFixAheadOfUbuntu::from_state($watch_unread, $now, $r5['state']['attempts']) === null,
	'on ours, but not read Ubuntu\'s build yet: no email, no incident (B5)', json_encode($sent));
// B6: a machine silent for more than a day does not hold it, as for a retirement.
$watch_silent = $watch;
$watch_silent['nodes'] = array($held_node(null, true, $now - PackageFixAuto::SILENT_SECONDS - 60));
$r6 = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'watch_state' => $watch_silent, 'write' => $inub_write, 'build' => $count_build)));
check($sent === array() && IncidentSourceFixAheadOfUbuntu::from_state($watch_silent, $now, $r6['state']['attempts']) === null,
	'a machine silent past a day: not held (B6)', json_encode($sent));

section('Ubuntu caught up with an automatic build: retired by the run, never built again');
// openssl 3.5.5-1ubuntu3.8, 2026-12-04: every machine handed our build back
// while Ubuntu's tracker still showed the CVE as needed.
$sent = array(); $issued = array(); $channel = array();
$built = $line('8.5.4-0ubuntu1.5+joinery1');
$built['ubuntu_base'] = '8.5.4-0ubuntu1.5';
$back = function ($id, $at, $handed, array $extra = array()) {
	return array('id' => $id, 'name' => 'n' . $id, 'reported_at' => $at, 'fixes' => array($extra + array('source' => 'php8.5',
		'version' => '8.5.4-0ubuntu1.5+joinery1', 'installed' => $handed === null, 'handed_back' => $handed, 'ubuntu_lacks' => null,
		'ahead_of_build' => null, 'for_base' => false, 'source_refused' => false)));
};
$caught = $watch;
$caught['sources']['php8.5']['unfixed']['CVE-2026-115560']['status'] = 'needed';
$caught['recipes'] = array('php8.5' => array('version' => '8.5.4-0ubuntu1.5+joinery1', 'ubuntu_base' => '8.5.4-0ubuntu1.5',
	'cves' => array('CVE-2026-115560' => array('status' => 'needed', 'version' => ''))));
$caught['nodes'] = array($back(1, $now, '8.5.4-0ubuntu1.6'), $back(2, $now, '8.5.4-0ubuntu1.6'));
$rolled = array('automatic' => array('php8.5' => $built), 'wide_lines' => array('php8.5' => $built), 'wide_withdrawn' => array(),
	'attempts' => array('php8.5 CVE-2026-115560' => array('status' => 'built', 'step' => 'build', 'reason' => '', 'at' => $now, 'inputs' => '')),
	'notified' => array('found php8.5 CVE-2026-115560' => $now), 'withdrawn' => array());
$channel = array('serial' => 5, 'set' => PackageFixChannel::setHash(array('php8.5' => $built), array()), 'wide' => true);
$count_builds = 0;
$no_build = function ($source) use (&$count_builds) { $count_builds++; throw new Exception('nothing is to be built here'); };

check(PackageFixAuto::everyMachineHandedBack($caught['nodes'], 'php8.5', $now) === true, 'every machine handed back');
check(PackageFixAuto::everyMachineHandedBack(array($back(1, $now, '8.5.4-0ubuntu1.6'), $back(2, $now, null)), 'php8.5', $now) === false,
	'one machine still on ours: not every machine');
check(PackageFixAuto::everyMachineHandedBack(array($back(1, $now, '8.5.4-0ubuntu1.6'), $back(2, $now, null, array('for_base' => true))), 'php8.5', $now) === false,
	'a container host keeping it for its containers\' base holds it too');
check(PackageFixAuto::everyMachineHandedBack(array($back(1, $now, '8.5.4-0ubuntu1.6'), $back(2, $now - 2 * 86400, null)), 'php8.5', $now) === true,
	'a machine silent for two days is not waited for');
check(PackageFixAuto::everyMachineHandedBack(array(), 'php8.5', $now) === false, 'no machine reporting it: nothing is retired');

$nodes = $caught['nodes'];
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => $rolled, 'watch_state' => $caught, 'build' => $no_build)));
check(isset($r['state']['automatic']['php8.5']) && $issued === array(),
	'the watch has not recorded the fix as read in Ubuntu\'s build yet: not retired, or it would be built again', $r['message']);

$caught['verified'] = array('php8.5 CVE-2026-115560' => '8.5.4-0ubuntu1.6');
$nodes = array($back(1, $now, '8.5.4-0ubuntu1.6'), $back(2, $now, null));
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => $rolled, 'watch_state' => $caught, 'build' => $no_build)));
check(isset($r['state']['automatic']['php8.5']) && $issued === array(), 'a machine still on ours: not retired', $r['message']);

$nodes = $caught['nodes'];
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => $rolled, 'watch_state' => $caught, 'build' => $no_build)));
check(!isset($r['state']['automatic']['php8.5']) && ($r['state']['retired']['php8.5']['ubuntu'] ?? '') === '8.5.4-0ubuntu1.6',
	'every machine handed back and the fix is held as verified: retired', $r['message']);
check(count($issued) === 1 && $issued[0]['wide'] === true && $issued[0]['lines'] === array() && $issued[0]['withdrawn'] === array(),
	'the set without it goes to every machine at once, and nothing is marked withdrawn', json_encode($issued));
check($sent === array() && $count_builds === 0, 'nobody is emailed and nothing is built');

// The next hour's watch: the recipe is gone, the tracker still says needed.
$after = $caught;
$after['recipes'] = array();
check(UpstreamFixWatch::conclusions($after, $now)['build'] === array() && IncidentSourceFixAheadOfUbuntu::from_state($after, $now) === null,
	'held as verified, the CVE is not asked for again and raises nothing');
$r2 = PackageFixAuto::run($opts(array('now' => $now + 3600, 'state' => $r['state'], 'watch_state' => $after, 'build' => $no_build)));
check($count_builds === 0 && !isset($r2['state']['automatic']['php8.5']) && count($issued) === 1, 'the next run builds nothing and issues nothing', $r2['message']);
unset($after['verified']);
check(count(UpstreamFixWatch::conclusions($after, $now)['build']) === 1, 'without the verified record it would have been asked for again');

// A person's recipe is a person's to retire.
$issued = array();
$channel = array('serial' => 5, 'set' => PackageFixChannel::setHash(array('php8.5' => $built), array()), 'wide' => true);
$person = $rolled;
$person['automatic'] = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => $person, 'watch_state' => $caught, 'tree_lines' => array('php8.5' => $built), 'build' => $no_build)));
check($issued === array() && !isset($r['state']['retired']['php8.5']), 'a person\'s recipe is never retired by the run', $r['message']);

section('A new fix and an earlier one cannot go into one build: it stops, and asks');

// The real writer under the runner: our build on Ubuntu's 1.6 closes $A; Ubuntu's 1.7 moved the
// code beside it, so its patch no longer fits; then $B comes, whose patch does.
$A = 'CVE-2026-115560';
$B = 'CVE-2026-118888';
$wj = harness_scratch_dir('package_fix_keep');
$wj_diff = function (string $rel, string $old, string $new) use ($wj) {
	file_put_contents($wj . '/old', $old); file_put_contents($wj . '/new', $new);
	$o = array();
	exec('diff -u --label ' . ($old === '' ? '/dev/null' : 'a/' . $rel) . ' --label b/' . $rel . ' ' . escapeshellarg($wj . '/old') . ' ' . escapeshellarg($wj . '/new'), $o);
	return implode("\n", $o) . "\n";
};
$a_c = "line1\nline2\nline3\nline4\nline5\n";
$wj_tree = function (string $name, string $text) use ($wj) {
	mkdir($wj . '/' . $name . '/src', 0700, true); mkdir($wj . '/' . $name . '/debian', 0700, true);
	file_put_contents($wj . '/' . $name . '/src/a.c', $text);
	file_put_contents($wj . '/' . $name . '/debian/control', "Source: php8.5\n\nPackage: php8.5-common\n");
	return $wj . '/' . $name;
};
$trees = array('8.5.4-0ubuntu1.6' => $wj_tree('t6', $a_c), '8.5.4-0ubuntu1.7' => $wj_tree('t7', str_replace('line3', 'line3 moved', $a_c)));
mkdir($wj . '/fixes', 0700);
file_put_contents($wj . '/fixes/UPSTREAMS', "source=php8.5 git=https://github.com/php/php-src.git tag=php-{v} line=2 ids=GHSA release_url= sig_url=\n");
$wj_commit = function (string $c, string $diff) { return array('sha' => str_repeat($c, 40), 'url' => 'https://github.com/php/php-src/commit/' . str_repeat($c, 40), 'subject' => 'Fix ' . $c, 'patch' => $diff); };
$wj_found = array(
	$A => array($wj_commit('a', $wj_diff('src/a.c', $a_c, str_replace('line2', 'line2 fixed', $a_c)))),
	$B => array($wj_commit('b', $wj_diff('src/b.c', '', "int b = 1;\n"))),
);
$base_now = '8.5.4-0ubuntu1.6';
$keeps = array();
$wj_write = function ($source, $want, $keep) use ($wj, &$trees, &$wj_found, &$base_now, &$keeps) {
	$keeps[] = $keep;
	return PackageFixRecipeWriter::write($source, $want, $keep + array('ubuntu_version' => $base_now, 'auto_dir' => $wj . '/auto', 'fixes_dir' => $wj . '/fixes',
		'source_dir' => $wj . '/source', 'date' => '2026-11-22',
		'provider' => function ($s, $v) use (&$trees) { return array('dsc_sha256' => hash('sha256', $v), 'tree' => $trees[$v]); },
		'finder' => function ($s, $cve, $ctx) use (&$wj_found) {
			return isset($wj_found[$cve]) ? array('commits' => $wj_found[$cve], 'reason' => '', 'fixed_version' => '8.5.13')
				: array('commits' => array(), 'reason' => 'no upstream commit names ' . $cve, 'fixed_version' => '');
		}));
};
$builds = 0;
$wj_fail = false;
// What a build makes is the recipe's: its version, and the holes it names.
$wj_build = function ($source) use ($wj, $line, &$builds, &$wj_fail) {
	$builds++;
	if ($wj_fail) { throw new Exception('the build exited 1'); }
	preg_match('/^cves=(.*)$/m', (string)file_get_contents($wj . '/auto/php8.5/RECIPE'), $m);
	return array('cves' => $m[1]) + $line(PackageFixRecipeWriter::versionIn($wj . '/auto/php8.5'));
};
$asks = function (array $cves, array $watch_more = array()) use ($watch) {
	$w = $watch_more + $watch;
	$one = $w['sources']['php8.5']['unfixed']['CVE-2026-115560'];
	$w['sources']['php8.5']['unfixed'] = array();
	foreach ($cves as $c) { $w['sources']['php8.5']['unfixed'][$c] = $one; }
	return $w;
};
$wj_run = function (int $at, array $state, array $cves, array $more = array()) use ($opts, $asks, $wj, $wj_write, $wj_build) {
	return PackageFixAuto::run($opts($more + array('now' => $at, 'state' => $state, 'watch_state' => $asks($cves), 'auto_dir' => $wj . '/auto', 'write' => $wj_write, 'build' => $wj_build,
		// No server here takes a build, and none is waited for.
		'soak_hours' => 10000)));
};
$wj_recipe = function () use ($wj) { return (string)file_get_contents($wj . '/auto/php8.5/RECIPE'); };

$sent = array(); $issued = array(); $channel = array(); $nodes = array();
$day0 = $now;
$r = $wj_run($day0, array(), array($A));
$v1 = '8.5.4-0ubuntu1.6+joinery1';
check(($r['state']['automatic']['php8.5']['version'] ?? '') === $v1 && ($r['state']['attempts']['php8.5 ' . $A]['version'] ?? '') === $v1,
	'the first fix is built, and the record says in which build', json_encode($r['state']['attempts'] ?? null));
// Ubuntu puts out 1.7; the finder no longer finds $A's commit; $B comes.
$base_now = '8.5.4-0ubuntu1.7';
$wj_kept = $wj_found[$A];
unset($wj_found[$A]);
$sent = array(); $n_issued = count($issued); $recipe_before = $wj_recipe();
$r = $wj_run($day0 + 86400, $r['state'], array($B));
$st = $r['state'];
check($builds === 1 && count($issued) === $n_issued && $wj_recipe() === $recipe_before && ($st['automatic']['php8.5']['version'] ?? '') === $v1,
	'nothing is built and nothing is issued: every server keeps the build that closes the first', json_encode(array($builds, count($issued), $st['automatic'] ?? null)));
check(end($keeps)['held'] === array($A) && end($keeps)['without'] === array(), 'the writer is told which holes the build on offer closes', json_encode(end($keeps)['held']));
check(($st['would_lose']['php8.5']['lost'] ?? null) === array($A => 'no upstream commit names ' . $A) && ($st['would_lose']['php8.5']['new'] ?? null) === array($B),
	'the record holds the question: which would open, which would close', json_encode($st['would_lose'] ?? null));
check(($st['attempts']['php8.5 ' . $B]['status'] ?? '') === 'needs_person' && $st['attempts']['php8.5 ' . $B]['step'] === PackageFixAuto::STEP_KEEPING
	&& ($st['attempts']['php8.5 ' . $A]['status'] ?? '') === 'built', 'the new fix waits for a person; the earlier one stands', json_encode($st['attempts']));
$body = (string)($sent[0][1]['body'] ?? '');
check(count($sent) === 1 && $sent[0][1]['kind'] === 'needs_person' && strpos($body, 'every server keeps the build it has, with ' . $A . ' closed and ' . $B . ' open') !== false
	&& strpos($body, '"Build it without the fix for ' . $A . '" closes ' . $B . ' and opens ' . $A) !== false && strpos($body, 'keeps Ubuntu\'s') === false,
	'one email: what each server has, and what the choice is', $body);
check(PackageFixAuto::plainReason(PackageFixAuto::STEP_KEEPING, $st['attempts']['php8.5 ' . $B]['reason']) === 'this fix and one in the build the servers have could not go into one build',
	'the page\'s plain words for it');
$question = PackageFixAuto::openQuestion($st, 'php8.5');
$press = PackageFixAuto::withoutRequest($question);
check($press === 'without ' . $A . ' for ' . $B && PackageFixAuto::openQuestion($st, 'openssl') === array() && PackageFixAuto::withoutRequest(array()) === '', 'what the button asks for spells both out', $press);

$r = $wj_run($day0 + 2 * 86400, $st, array($B));
check($builds === 1 && count($sent) === 1 && ($r['state']['would_lose']['php8.5']['new'] ?? null) === array($B), 'looked at again the next day: still asked, told once', json_encode(array_column(array_column($sent, 1), 'title')));
$st = $r['state'];
// Only for the question that stands.
foreach (array('without ' . $B . ' for ' . $A => 'the other way about', 'without ' . $A . ' CVE-2026-1 for ' . $B => 'one hole more', 'without ' . $A => 'half of it', 'without ' => 'nothing') as $asked_for => $what) {
	$r = $wj_run($day0 + 2 * 86400 + 600, $st, array($B), array('retry_requests' => array('php8.5' => $asked_for)));
	check($builds === 1 && strpos($r['message'], 'ignored a build of php8.5 without an earlier fix') !== false && empty($r['state']['would_lose']['php8.5']['agreed']), 'a request for ' . $what . ' is ignored', $r['message']);
}
$r = $wj_run($day0 + 2 * 86400 + 600, array('would_lose' => array()) + $st, array($B), array('retry_requests' => array('php8.5' => $press)));
check($builds === 1 && strpos($r['message'], 'ignored') !== false, 'and so is one where nothing was asked', $r['message']);
// A plain Try again asks again, and answers nothing.
$r = $wj_run($day0 + 2 * 86400 + 600, $st, array($B), array('retry_requests' => array('php8.5' => PackageFixAuto::RETRY_STOPPED)));
check($builds === 1 && ($r['state']['would_lose']['php8.5']['new'] ?? null) === array($B) && empty($r['state']['would_lose']['php8.5']['agreed']), 'a plain Try again looks again, and asks again', $r['message']);

// Yes, and the build fails: the yes stands for the next try.
$wj_fail = true;
$sent = array();
$r = $wj_run($day0 + 2 * 86400 + 1200, $st, array($B), array('retry_requests' => array('php8.5' => $press)));
check($builds === 2 && !empty($r['state']['would_lose']['php8.5']['agreed']) && PackageFixAuto::openQuestion($r['state'], 'php8.5') === array() && $wj_recipe() === $recipe_before
	&& ($r['state']['automatic']['php8.5']['version'] ?? '') === $v1, 'pressed: it is built; that build fails: the earlier one stands, and it is not asked twice', $r['message']);
$wj_fail = false;
$later = $wj_run($day0 + 3 * 86400, $r['state'], array($B));
check($builds === 3 && ($later['state']['automatic']['php8.5']['cves'] ?? '') === $B, 'the next day it is built with that yes', $later['message']);
// The yes was for this hole: once it is no longer asked for, the next one is a new question.
$wj_found['CVE-2026-119999'] = array($wj_commit('c', $wj_diff('src/c.c', '', "int c = 1;\n")));
// Back to where the build that closes the first stands.
exec('rm -rf ' . escapeshellarg($wj . '/auto/php8.5') . ' && cp -a ' . escapeshellarg($wj . '/auto/.kept/php8.5/' . $v1) . ' ' . escapeshellarg($wj . '/auto/php8.5'));
$other = $wj_run($day0 + 3 * 86400, $r['state'], array('CVE-2026-119999'));
check($builds === 3 && ($other['state']['would_lose']['php8.5']['new'] ?? null) === array('CVE-2026-119999') && empty($other['state']['would_lose']['php8.5']['agreed']),
	'a yes for one new fix is no yes for the next', json_encode($other['state']['would_lose'] ?? null));

// Yes, and it is built.
$sent = array(); $n_issued = count($issued);
$r = $wj_run($day0 + 2 * 86400 + 1200, $st, array($B), array('retry_requests' => array('php8.5' => $press)));
$v2k = '8.5.4-0ubuntu1.7+joinery2';
check($builds === 4 && ($r['state']['automatic']['php8.5']['version'] ?? '') === $v2k && $r['state']['automatic']['php8.5']['cves'] === $B && !isset($r['state']['would_lose']['php8.5'])
	&& count($issued) === $n_issued + 1 && end($issued)['wide'] === false, 'pressed: built without the earlier fix, to the test servers first, and the question is over', json_encode($r['state']['automatic'] ?? null));
check(strpos((string)($sent[0][1]['body'] ?? ''), 'Built without the fix for ' . $A . ', as chosen on the Fleet Security page') !== false && strpos($r['message'], 'without the fix for ' . $A) !== false,
	'the email says what it lacks', (string)($sent[0][1]['body'] ?? ''));
// From now on the first is not built: the watch asks for it again, and it is tried again.
$st = $r['state'];
$sent = array();
$r = $wj_run($day0 + 3 * 86400, $st, array($A));
check($builds === 4 && ($r['state']['attempts']['php8.5 ' . $A]['status'] ?? '') === 'needs_person' && count($sent) === 1 && ($r['state']['automatic']['php8.5']['cves'] ?? '') === $B,
	'a fix the build on offer no longer names is not counted as built: it is tried again, and a person told', json_encode($r['state']['attempts']));
$wj_found[$A] = array($wj_commit('a', $wj_diff('src/a.c', str_replace('line3', 'line3 moved', $a_c), str_replace(array('line2', 'line3'), array('line2 fixed', 'line3 moved'), $a_c))));
$r = $wj_run($day0 + 4 * 86400, $r['state'], array($A));
check($builds === 5 && ($r['state']['automatic']['php8.5']['cves'] ?? '') === $B . ' ' . $A, 'once its patch is found the next build has both', json_encode($r['state']['automatic'] ?? null));
$wj_found[$A] = $wj_kept;

// Two new fixes come, and one of them can be carried by nothing: it is no part of the question.
$standing_again = function () use ($wj, $v1, $line, $A) {
	exec('rm -rf ' . escapeshellarg($wj . '/auto'));
	mkdir($wj . '/auto/php8.5/patches', 0700, true);
	file_put_contents($wj . '/auto/php8.5/RECIPE', "state=active\nubuntu_source=php8.5 8.5.4-0ubuntu1.6\ndsc_sha256=" . hash('sha256', 'x') . "\nrevision=1\ncves={$A}\nchangelog_from=php8.5-common\ndate=2026-11-22\ntest=default\nmade_by=automatic\n");
	return array('automatic' => array('php8.5' => array('cves' => $A) + $line($v1)), 'wide_lines' => array('php8.5' => array('cves' => $A) + $line($v1)),
		'attempts' => array('php8.5 ' . $A => array('status' => 'built', 'version' => $v1, 'inputs' => 'then')));
};
unset($wj_found[$A]);
$D = 'CVE-2026-117777';
$sent = array(); $channel = array(); $n_builds = $builds;
$r = $wj_run($day0, $standing_again(), array($B, $D));
$body = (string)($sent[0][1]['body'] ?? '');
check($builds === $n_builds && $r['state']['would_lose']['php8.5']['new'] === array($B) && $r['state']['attempts']['php8.5 ' . $D]['step'] === 'finding the fix'
	&& strpos($body, 'In neither: ' . $D . '.') !== false, 'a second new fix that no build can carry is told apart, with its own reason', json_encode($r['state']['attempts']) . $body);

// The new fix is in Ubuntu's own new build, and the earlier one's patch still fits it.
$wj_found[$A] = $wj_found['CVE-2026-119999'];
$sent = array(); $channel = array();
$in_next = function ($source, $want, $keep) use ($wj_write, $B) {
	$w = call_user_func($wj_write, $source, array_diff_key($want, array($B => 1)), $keep);
	return array('in_ubuntu' => array($B => 'already carries it (abc Fix)')) + $w;
};
$r = $wj_run($day0, $standing_again(), array($B), array('write' => $in_next));
$body = (string)($sent[0][1]['body'] ?? '');
check($builds === $n_builds + 1 && ($r['state']['attempts']['php8.5 ' . $B]['status'] ?? '') === 'in_ubuntu' && ($r['state']['automatic']['php8.5']['version'] ?? '') === $v2k
	&& strpos($body, 'our build was made again on Ubuntu\'s newer one') !== false && strpos($body, 'already has the fix for ' . $B) !== false, 'the new fix is in Ubuntu\'s new build: ours is made again on it, and the email says so', json_encode($r['message']) . $body);
// That build fails: the servers stay on our older one, so the new hole is open on them, and a person hears why.
$wj_fail = true;
$sent = array(); $channel = array();
$on_old = array('write' => $in_next, 'watch_state' => $asks(array($B), array('nodes' => array(array('name' => 'one', 'reported_at' => $day0, 'fixes' => array(array('source' => 'php8.5', 'installed' => $v1, 'handed_back' => null)))))));
$r = $wj_run($day0, $standing_again(), array(), $on_old);
$body = (string)($sent[0][1]['body'] ?? '');
check(count($sent) === 1 && $sent[0][1]['kind'] === 'needs_person' && $r['state']['automatic']['php8.5']['version'] === $v1 && $r['state']['attempts']['php8.5 ' . $B]['status'] === 'needs_person'
	&& $r['state']['attempts']['php8.5 ' . $B]['reason'] === 'the build exited 1', 'ours could not be made again on it: told as a failed build, and the page has the reason', json_encode($r['state']['attempts']) . $body);
check(strpos($body, 'Not done: the build or the package\'s own tests failed.') !== false && strpos($body, 'every server keeps the PHP 8.5 it has, which still has this hole.') !== false
	&& strpos($body, 'Ubuntu\'s newer PHP 8.5 already has the fix for ' . $B . '. The servers stay on our build') !== false && strpos($body, 'whenever Ubuntu ships one') === false
	&& strpos($body, '"build the package fix for php8.5, ' . $A . '"') !== false, 'the email says what Ubuntu has, why the servers do not, and what to have built', $body);
$n_builds = $builds;
$r = $wj_run($day0 + 600, $r['state'], array(), $on_old);
check($builds === $n_builds && count($sent) === 1, 'not built again on the next run, and told once', json_encode(array_column(array_column($sent, 1), 'title')));
$sent = array(); $channel = array();
$r = $wj_run($day0, $standing_again(), array($B, $D), array('write' => function ($source, $want, $keep) use ($in_next, $D) {
	$w = call_user_func($in_next, $source, array_diff_key($want, array($D => 1)), $keep);
	$w['carried'][] = $D;
	return $w;
}));
$body = (string)($sent[0][1]['body'] ?? '');
check(count($sent) === 1 && strpos($body, 'Ubuntu\'s own update fixes ' . $D . ' whenever Ubuntu ships one.') !== false && strpos($body, '"build the package fix for php8.5, ' . $A . ' ' . $D . '"') !== false,
	'with one Ubuntu has not fixed beside it: each told for what it is', $body);
// What the build on offer closes is not open on any server, whatever came of the next one (asked for where the record of its attempt is lost).
$r = $wj_run($day0, array('attempts' => array()) + $standing_again(), array($A, $B), array('write' => function ($source, $want, $keep) use ($in_next, $A) {
	$w = call_user_func($in_next, $source, $want, $keep);
	$w['in_ubuntu'][$A] = 'already carries it (x)';
	return $w;
}));
check($r['state']['attempts']['php8.5 ' . $A]['status'] === 'in_ubuntu' && $r['state']['attempts']['php8.5 ' . $B]['status'] === 'needs_person', 'one the build on offer closes needs nobody', json_encode($r['state']['attempts']));
// Nothing was built because that would open the earlier one: the question is of the new one Ubuntu has not, and the other is told for what it is.
$r = $wj_run($day0, $standing_again(), array($B, $D), array('write' => function () use ($A, $B, $D) {
	return array('status' => 'would_lose', 'carried' => array($D), 'lost' => array($A => 'no upstream commit names it'), 'in_ubuntu' => array($B => 'already carries it (x)'));
}));
check($r['state']['attempts']['php8.5 ' . $B]['status'] === 'in_ubuntu' && $r['state']['would_lose']['php8.5']['new'] === array($D), 'a question asks nothing of one Ubuntu has', json_encode(array($r['state']['attempts'], $r['state']['would_lose'])));
// No build of ours on offer: the servers take Ubuntu's, which closes it.
$r = $wj_run($day0, array(), array($B, $D), array('write' => function () use ($wj, $B, $D) {
	return array('status' => 'written', 'dir' => $wj . '/auto/php8.5', 'carried' => array($D), 'in_ubuntu' => array($B => 'already carries it (x)'));
}));
check($r['state']['attempts']['php8.5 ' . $B]['status'] === 'in_ubuntu' && $r['state']['attempts']['php8.5 ' . $D]['status'] === 'needs_person', 'nor one Ubuntu closes where no build of ours stands in between', json_encode($r['state']['attempts']));
$wj_fail = false;
$wj_found[$A] = $wj_kept;

// Yes for B; its build fails, and the next day B's commit cannot be read while another new fix is there.
unset($wj_found[$A]);
$M = 'CVE-2026-119999';
$sent = array(); $channel = array();
$r = $wj_run($day0, $standing_again(), array($B));
$wj_fail = true;
$r = $wj_run($day0 + 600, $r['state'], array($B), array('retry_requests' => array('php8.5' => $press)));
$wj_fail = false;
$wj_b = $wj_found[$B]; unset($wj_found[$B]);
$n_builds = $builds;
$r = $wj_run($day0 + 86400, $r['state'], array($B, $M));
check(end($keeps)['without'] === array($A) && end($keeps)['for'] === array($B), 'the writer is told for which new fix the yes was', json_encode(array_diff_key(end($keeps), array('watch_state' => 1))));
check($builds === $n_builds && $r['state']['automatic']['php8.5']['cves'] === $A && $r['state']['would_lose']['php8.5']['new'] === array($M) && empty($r['state']['would_lose']['php8.5']['agreed'])
	&& $r['state']['attempts']['php8.5 ' . $B]['step'] === 'finding the fix', 'a yes for one new fix opens nothing for another: that is a question of its own', json_encode(array($r['message'], $r['state']['would_lose'] ?? null)));
$wj_found[$B] = $wj_b;

// Ubuntu's new build closes the first itself, and its tracker shows it open for days more.
$t8 = $wj_tree('t8', str_replace('line2', 'line2 fixed', $a_c));
file_put_contents($t8 . '/debian/changelog', "php8.5 (8.5.4-0ubuntu1.8) x; urgency=medium\n\n  * SECURITY UPDATE: {$A}\n\nphp8.5 (8.5.4-0ubuntu1.6) x; urgency=medium\n\n  * older\n");
$trees['8.5.4-0ubuntu1.8'] = $t8;
$base_now = '8.5.4-0ubuntu1.8';
$wj_found[$A] = $wj_kept;
$st = $standing_again();
file_put_contents($wj . '/auto/php8.5/patches/0001-' . $A . '.patch', 'Origin: ' . $wj_kept[0]['url'] . "\n\n" . $wj_kept[0]['patch']);
$read = array();
$recorded = array('fingerprints' => function ($l) use (&$read, $A) { $read[] = $l['version']; return array(array('0001-' . $A . '.patch', "line1\036line2 fixed\036line3")); });
$sent = array(); $channel = array(); $n_builds = $builds;
// The watch knows our build closes the first: it does not ask for it, though Ubuntu's tracker has it open.
$covered = array('recipes' => array('php8.5' => array('version' => $v1, 'ubuntu_base' => '8.5.4-0ubuntu1.6', 'cves' => array($A => array('status' => 'needed', 'version' => '')))));
$first_day = array('watch_state' => $asks(array($A, $B), $covered)) + $recorded;
$r = $wj_run($day0, $st, array(), $first_day);
$v8 = '8.5.4-0ubuntu1.8+joinery2';
check($r['state']['automatic']['php8.5']['version'] === $v8 && $r['state']['automatic']['php8.5']['cves'] === $B && $read === array($v1) && $r['state']['settled'] === array('php8.5 ' . $A => array('on' => '8.5.4-0ubuntu1.8', 'code' => array("line1\036line2 fixed\036line3"))),
	'Ubuntu\'s new build closes the earlier one, by what our build recorded of its patch: ours is made without it, and the record says since when', json_encode(array($r['message'], $r['state']['settled'] ?? null, $read)));
$r = $wj_run($day0 + 300, $r['state'], array(), $first_day);
check(isset($r['state']['settled']['php8.5 ' . $A]), 'kept while the watch does not ask for it yet', json_encode($r['state']['settled'] ?? null));
// A server that keeps our new build for the second hole: Ubuntu's lacks that one.
$on_ours = array('nodes' => array(array('name' => 'one', 'reported_at' => $day0 + 4 * 86400, 'fixes' => array(array('source' => 'php8.5', 'installed' => $v8, 'handed_back' => null, 'ubuntu_lacks' => $B)))));
foreach (array(600 => 'on the next run', 86400 => 'the next day', 2 * 86400 => 'the day after') as $after => $when) {
	$sent = array();
	$r = $wj_run($day0 + $after, $r['state'], array($A), array('watch_state' => $asks(array($A), $on_ours)) + $recorded);
	check($builds === $n_builds + 1 && $sent === array() && ($r['state']['attempts']['php8.5 ' . $A]['status'] ?? '') === 'in_ubuntu', $when . ' the watch still asks for it: nothing is built, no person is needed, nobody is told', json_encode(array($r['message'], $r['state']['attempts'])));
}
check(IncidentSourceFixAheadOfUbuntu::from_state($asks(array($A), $on_ours), $day0 + 2 * 86400, $r['state']['attempts'], array('last_run' => $day0 + 2 * 86400) + $r['state']) === null, 'nor is there an alarm');
$unread = $asks(array()); $unread['sources']['php8.5']['error'] = 'Ubuntu\'s tracker could not be read';
$still = $wj_run($day0 + 3 * 86400, $r['state'], array(), array('watch_state' => $unread));
check(isset($still['state']['settled']['php8.5 ' . $A]), 'a tracker that could not be read takes nothing off the record');
$r = $wj_run($day0 + 3 * 86400, $r['state'], array());
check(!isset($r['state']['attempts']['php8.5 ' . $A]) && !isset($r['state']['settled']['php8.5 ' . $A]), 'Ubuntu\'s tracker no longer lists it: off the record, so a fix Ubuntu takes out again is looked for like any other');
// What a build recorded is read by that build's own line, whichever of the sets holds it.
$asked_of = array();
$lines_of = array('automatic' => array('php8.5' => $line('1+joinery3')), 'wide_lines' => array('php8.5' => $line('1+joinery2')), 'before' => array('php8.5' => $line('1+joinery1')));
PackageFixAuto::run($opts(array('now' => $day0, 'state' => $lines_of, 'watch_state' => $asks(array($B)), 'auto_dir' => $wj . '/auto_lines', 'tree_lines' => array('php8.5' => $line('1+joinery0')),
	'fingerprints' => function ($l) { return array(array('p', $l['version'])); },
	'write' => function ($source, $want, $keep) use (&$asked_of) {
		foreach (array('1+joinery0', '1+joinery1', '1+joinery2', '1+joinery3', '1+joinery4') as $v) { $asked_of[$v] = $keep['fingerprints']($v)[0][1] ?? null; }
		return array('status' => 'failed', 'failed' => array('x' => 'y'));
	})));
check($asked_of === array('1+joinery0' => '1+joinery0', '1+joinery1' => '1+joinery1', '1+joinery2' => '1+joinery2', '1+joinery3' => '1+joinery3', '1+joinery4' => null),
	'what a build recorded is read by its own line, and nothing for a build no line names', json_encode($asked_of));
$base_now = '8.5.4-0ubuntu1.7';
unset($wj_found[$A]);

section('A built fix is built while the build on offer names it');

// A release brings a build of a person's without the fix, on the day ours was made.
$st = $standing_again();
$st['attempts']['php8.5 ' . $A]['inputs'] = PackageFixAuto::retryInputs('/nonexistent', 'php8.5', array(), array(array('cve' => $A, 'fixed_in' => '8.5.13')), $asks(array($A)), $day0);
$persons = array('tree_lines' => array('php8.5' => array('cves' => $B) + $line('8.5.4-0ubuntu1.7+joinery9')));
$wj_found[$A] = $wj_found[$M];
$channel = array(); $n_builds = $builds;
$low = array('build' => function ($source) use ($wj_build, $line, $A) { $wj_build($source); return array('cves' => $A) + $line('8.5.4-0ubuntu1.7+joinery2'); });
$r = $wj_run($day0, $st, array($A), $persons + $low);
check($builds === $n_builds + 1, 'one that has just left the set is tried at once, not the next day', $r['message']);
$r = $wj_run($day0 + 600, $r['state'], array($A), $persons + $low);
check($builds === $n_builds + 1, 'the set takes the person\'s higher build all the same: not built again every ten minutes', $r['message']);
$r = $wj_run($day0 + 86400, $r['state'], array($A), $persons + $low);
check($builds === $n_builds + 2, 'but daily', $r['message']);
$wj_found[$A] = $wj_kept;

$att = array('status' => 'built', 'version' => 'x+joinery1');
$named = array('php8.5' => array('cves' => $A));
check(PackageFixAuto::builtStanding($att, 'php8.5', $A, $named, array()) === 'offered' && PackageFixAuto::builtStanding($att, 'php8.5', $B, $named, array()) === 'lapsed'
	&& PackageFixAuto::builtStanding($att, 'php8.5', $A, array(), array()) === 'lapsed', 'named by the line on offer, or not');
check(PackageFixAuto::builtStanding($att, 'php8.5', $B, $named, array('withdrawn' => array('php8.5' => array('x+joinery1')))) === 'pulled'
	&& PackageFixAuto::builtStanding($att, 'php8.5', $B, $named, array('withdrawn' => array('php8.5' => array('x+joinery2')))) === 'lapsed', 'its own build was withdrawn: a person\'s Try again, and nothing else');
check(PackageFixAuto::builtStanding(array('status' => 'built'), 'php8.5', $B, $named, array('withdrawn' => array('php8.5' => array('x')))) === 'pulled'
	&& PackageFixAuto::builtStanding(array('status' => 'needs_person'), 'php8.5', $B, $named, array()) === '' && PackageFixAuto::builtStanding(null, 'php8.5', $B, $named, array()) === '',
	'a record that does not say which build: a withdrawal of the package counts');
$g = IncidentSourceFixAheadOfUbuntu::runner_groups(array(array('source' => 'php8.5', 'cve' => $B)), array('php8.5 ' . $B => $att), array('automatic' => $named));
check($g['untried'] === array('PHP 8.5' => array($B)) && $g['built'] === array(), 'the alarm counts such a one as still to be tried', json_encode($g));

section('Only entries that name a package of ours and a CVE are worked on');

$list_dir = function (string $dir) {
	$out = array();
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
	foreach ($it as $f) { $out[] = substr($f->getPathname(), strlen($dir) + 1) . ($f->isFile() ? '=' . file_get_contents($f->getPathname()) : ''); }
	sort($out);
	return $out;
};
$base = harness_scratch_dir('pfa_names');
$autod = $base . '/auto';
@mkdir($autod . '/php8.5/patches', 0755, true);
file_put_contents($autod . '/php8.5/RECIPE', "revision=1\n");
$entry = $watch['sources']['php8.5']['unfixed']['CVE-2026-115560'];
$with = function (array $extra) use ($watch) {
	$w = $watch;
	foreach ($extra as $source => $unfixed) {
		$w['sources'][$source] = array('checked_at' => $w['checked_at'], 'error' => '', 'driver' => '', 'unfixed' => $unfixed + ($w['sources'][$source]['unfixed'] ?? array()));
	}
	return $w;
};
foreach (array(
	'a name that is no package name' => array(array('php8.5/patches' => array('CVE-2026-1001' => $entry)), 1),
	'a name with a line break after it' => array(array("php8.5\n" => array('CVE-2026-1001' => $entry)), 1),
	'a number that is no CVE' => array(array('php8.5' => array('CVE-2026-1' => $entry)), 1),
	'a package name we do not watch' => array(array('weird-package' => array('CVE-2026-1001' => $entry)), 0),
) as $what => list($extra, $told)) {
	$sent = array(); $issued = array(); $channel = array(); $nodes = array(); $writes = array();
	// The standing recipe's own copy aside.
	$folders = function () use ($list_dir, $base) { return array_values(preg_grep('~^auto/\\.kept(/php8\\.5(/unnamed(/|$)|$)|$)~', $list_dir($base), PREG_GREP_INVERT)); };
	$before = $folders();
	$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'auto_dir' => $autod, 'watch_state' => $with($extra))));
	check(count($writes) === 1 && $writes[0][0] === 'php8.5' && array_keys($writes[0][1]) === array('CVE-2026-115560')
		&& array_keys($r['state']['attempts']) === array('php8.5 CVE-2026-115560'),
		$what . ': nothing is written for it, and the honest entry beside it is built', json_encode(array($writes, $r['message'])));
	check($folders() === $before, '  the recipe folders are as they were', json_encode(array_diff($folders(), $before)));
	check(strpos($r['message'], 'passed over 1 entry of the watch\'s list') !== false, '  the run says it passed one over', $r['message']);
	check((int)($r['state']['malformed']['count'] ?? 0) === $told && (IncidentSourceFixListMalformed::from_state($r['state']) !== null) === ($told > 0),
		$told ? '  the watch never writes such an entry: an incident' : '  a name the watch may have held an hour ago: no incident', json_encode($r['state']['malformed'] ?? null));
}
$sent = array(); $issued = array(); $channel = array(); $writes = array();
$seen = array('malformed' => array('count' => 1, 'at' => $now));
$r = PackageFixAuto::run($opts(array('now' => $now + 3600, 'state' => $seen)));
check(isset($r['state']['malformed']), 'gone from the list: still told for a day');
$r = PackageFixAuto::run($opts(array('now' => $now + 86400 + 60, 'state' => $r['state'])));
check(!isset($r['state']['malformed']) && IncidentSourceFixListMalformed::from_state($r['state']) === null, 'and then it clears');
// A name the watch's own list lacks counts when the release's fixes, or the runner's own record, hold it.
$named = $with(array('imagemagick' => array('CVE-2026-1001' => $entry)));
foreach (array('the release\'s fixes' => array('tree_lines' => array('imagemagick' => array('source' => 'imagemagick') + $line('1-1+joinery1')), 'state' => array()),
	'the runner\'s record' => array('state' => array('automatic' => array('imagemagick' => array('source' => 'imagemagick') + $line('1-1+joinery1'))))) as $who => $o) {
	$issued = array(); $channel = array(); $writes = array();
	PackageFixAuto::run($opts($o + array('now' => $now, 'watch_state' => $named)));
	check(in_array('imagemagick', array_column($writes, 0), true), 'a package named by ' . $who . ' is worked on', json_encode(array_column($writes, 0)));
}
// The copy of the standing recipe never goes through a link.
$away = $base . '/away';
@mkdir($away);
harness_remove_tree($autod . '/.kept');
@mkdir($autod . '/.kept/php8.5', 0755, true);
symlink($away, $autod . '/.kept/php8.5/unnamed');
$issued = array(); $channel = array(); $writes = array();
$r = PackageFixAuto::run($opts(array('now' => $now, 'state' => array(), 'auto_dir' => $autod)));
check($list_dir($away) === array() && $writes === array() && $r['status'] === 'error' && strpos($r['message'], 'something is there already') !== false,
	'a link where the recipe\'s copy goes: the run stops and says so, nothing is written through it', $r['message']);
@unlink($autod . '/.kept/php8.5/unnamed');

section('Withdrawing a build goes back to the one before it, its line and its recipe');

$A = 'CVE-2026-115560';
$B = 'CVE-2026-115561';
$C = 'CVE-2026-115562';
$fix = function (int $rev, string $cves) use ($line) { return array('cves' => $cves) + $line('8.5.4-0ubuntu1.6+joinery' . $rev); };
$a1 = $fix(1, $A);
$b2 = $fix(2, "$A $B");
$c3 = $fix(3, "$A $B $C");
// What the watch asks for, and what it counts as carried by the set served.
$asks = function (array $open, array $carried) use ($watch, $entry) {
	$w = $watch;
	$w['sources']['php8.5']['unfixed'] = array_fill_keys($open, $entry);
	$w['recipes'] = $carried ? array('php8.5' => array('version' => 'x', 'ubuntu_base' => '8.5.4-0ubuntu1.6',
		'cves' => array_fill_keys($carried, array('status' => 'needed', 'version' => '')))) : array();
	return $w;
};
$root = harness_scratch_dir('pfa_back');
// A writer and a build that leave what the real ones do: a recipe folder named for its build, and that build's line.
$recipe_of = function (array $l) { return "ubuntu_source=php8.5 {$l['ubuntu_base']}\nrevision=" . substr(strrchr($l['version'], '+'), 8) . "\ncves={$l['cves']}\n"; };
$stands = function (string $dir) { return PackageFixRecipeWriter::versionIn($dir . '/php8.5'); };
$making = function (array $l, string $dir, $fails = false) use ($recipe_of, &$started_from, $stands) {
	return array('write' => function () use ($l, $dir, $recipe_of, &$started_from, $stands) {
		$started_from = $stands($dir);
		@mkdir($dir . '/php8.5/patches', 0755, true);
		file_put_contents($dir . '/php8.5/RECIPE', $recipe_of($l));
		return array('status' => 'written', 'dir' => $dir . '/php8.5', 'failed' => array());
	}, 'build' => function () use ($l, $fails) { if ($fails) { throw new Exception('tests failed'); } return $l; });
};
$v = function ($l) { return array_column($l, 'version'); };
// Fix A on every server, its recipe where the runner keeps it.
$world = function (string $name) use ($root, $recipe_of, $a1, $A, $now, &$issued, &$channel, &$sent, &$nodes, &$failing) {
	$dir = $root . '/' . $name;
	@mkdir($dir . '/php8.5/patches', 0755, true);
	file_put_contents($dir . '/php8.5/RECIPE', $recipe_of($a1));
	$issued = array(); $sent = array(); $nodes = array(); $failing = array();
	$channel = array('serial' => 1, 'set' => PackageFixChannel::setHash(array('php8.5' => $a1), array()), 'wide' => true);
	return array($dir, array('automatic' => array('php8.5' => $a1), 'wide_lines' => array('php8.5' => $a1), 'wide_withdrawn' => array(), 'withdrawn' => array(),
		'attempts' => array('php8.5 ' . $A => array('status' => 'built', 'at' => $now)), 'notified' => array('found php8.5 ' . $A => $now)));
};
$go = function (array $st, int $at, string $dir, array $w, array $extra = array()) use ($opts, $now) {
	return PackageFixAuto::run($opts($extra + array('now' => $now + $at, 'clock' => function () use ($now, $at) { return $now + $at; }, 'state' => $st, 'auto_dir' => $dir,
		'watch_state' => $w, 'write' => function () { throw new Exception('nothing is to be written here'); })));
};
$open = $asks(array($A, $B), array($A));
$all = $asks(array($A, $B), array($A, $B));

list($dir, $st) = $world('trial');
$r = $go($st, 0, $dir, $open, $making($b2, $dir));
check($v(end($issued)['lines']) === array($b2['version']) && end($issued)['wide'] === false && $started_from === $a1['version'],
	'the second fix is made from the first one\'s recipe and goes to the test machines first', $r['message']);
$nodes = array($holder(7, 'wd5', $b2['version'], $now + 3600));
$failing = array(7);
$r = $go($r['state'], 3600, $dir, $all);
$failing = array();
$r = $go($r['state'], 4200, $dir, $all);
$r = $go($r['state'], 4800, $dir, $all);
check(count($issued) === 2 && $issued[1]['wide'] === true && $v($issued[1]['lines']) === array($a1['version']) && $issued[1]['withdrawn'] === array('php8.5' => array($b2['version'])),
	'it fails its trial: one list for every machine, with the first fix and without the second', json_encode(array_map(function ($i) use ($v) { return array($v($i['lines']), $i['wide']); }, $issued)));
$g = IncidentSourceFixAheadOfUbuntu::runner_groups(array(array('source' => 'php8.5', 'cve' => $B)), $r['state']['attempts'], $r['state']);
check($g['pulled'] === array('PHP 8.5' => array($B)) && $g['built'] === array(), 'the second hole is counted as pulled back, not as on its way', json_encode($g));
// Another hole in the same package: made from the first fix's recipe.
$third = $asks(array($A, $B, $C), array($A, $B));
$r = $go($r['state'], 9000, $dir, $third, $making($fix(3, "$A $C"), $dir, true));
check($started_from === $a1['version'] && $stands($dir) === $a1['version'],
	'the next recipe starts from the build on offer, not from the withdrawn one; its own build failing puts that one back', json_encode(array($started_from, $stands($dir))));

// A build the machine ended leaves a recipe no build came of: the kept one stays the first fix's.
list($dir, $st) = $world('ended');
$left = $dir . '_left';
$m = $making($b2, $dir);
$go($st, 0, $dir, $open, array('write' => $m['write'], 'build' => function () use ($dir, $left) {
	exec('cp -a ' . escapeshellarg($dir) . ' ' . escapeshellarg($left));   // the folders as they stand when the machine ends it
	throw new Exception('ended');
}));
check($stands($left) === $b2['version'], 'fixture: the second fix\'s recipe stands, not built');
$go($st, 600, $left, $open, $making($fix(3, "$A $B"), $left, true));
check($stands($left) === $a1['version'], 'a recipe no build came of never takes the place of the kept one', $stands($left));

list($dir, $st) = $world('asked');
$r = $go($st, 0, $dir, $open, $making($b2, $dir));
$r = $go($r['state'], 600, $dir, $all, array('withdraw_requests' => array('php8.5' => $b2['version'])));
check(count($issued) === 2 && $issued[1]['wide'] === true && $v($issued[1]['lines']) === array($a1['version']), 'withdrawn by a person in its trial: the same', $r['message']);
// Try again: the next number, and on the test machines first.
$r = $go($r['state'], 1200, $dir, $open, array('retry_requests' => array('php8.5' => $b2['version'])) + $making($fix(3, "$A $B"), $dir));
check($started_from === $a1['version'] && end($issued)['wide'] === false && $v(end($issued)['lines']) === array('8.5.4-0ubuntu1.6+joinery3')
	&& $v($r['state']['wide_lines']) === array($a1['version']), 'tried again: built afresh beside the first fix, which every machine keeps meanwhile', $r['message']);

list($dir, $st) = $world('later');
$r = $go($st, 0, $dir, $open, $making($b2, $dir));
$nodes = array($holder(7, 'wd5', $b2['version'], $now + 7 * 3600));
$r = $go($r['state'], 60, $dir, $all);
$r = $go($r['state'], 7 * 3600, $dir, $all);
check($v($r['state']['wide_lines']) === array($b2['version']), 'the second fix passes its trial and every machine has it', $r['message']);
$n = count($issued);
$r = $go($r['state'], 30 * 86400, $dir, $all, array('withdraw_requests' => array('php8.5' => $b2['version'])));
check(count($issued) === $n + 1 && end($issued)['wide'] === true && $v(end($issued)['lines']) === array($a1['version']),
	'withdrawn when every machine has it: the first fix is back on every list at once', $r['message']);
$r = $go($r['state'], 30 * 86400 + 600, $dir, $third, $making($fix(3, "$A $C"), $dir));
check($started_from === $a1['version'], 'and the next recipe starts from it', (string)$started_from);
$r = $go($st, 0, $dir, $all, array('withdraw_requests' => array('php8.5' => $a1['version'])));
check(end($issued)['lines'] === array() && !isset($r['state']['automatic']['php8.5']), 'nothing stood before the first fix: withdrawn, no build of ours is offered', $r['message']);

// A third build takes the second one's place in the trial, and fails.
list($dir, $st) = $world('two');
$r = $go($st, 0, $dir, $open, $making($b2, $dir));
$r = $go($r['state'], 600, $dir, $third, $making($c3, $dir));
$r = $go($r['state'], 1200, $dir, $asks(array($A, $B, $C), array($A, $B, $C)), array('withdraw_requests' => array('php8.5' => $c3['version'])));
check($v(end($issued)['lines']) === array($a1['version']), 'a third build withdrawn while the second was never on every machine: back to the first', $r['message']);
$r = $go($r['state'], 1800, $dir, $asks(array($A, 'CVE-2026-115563'), array($A)), $making($fix(4, "$A CVE-2026-115563"), $dir));
check($started_from === $a1['version'], '  and to its recipe, not the second one\'s', (string)$started_from);

// The first fix is a person's, in the release.
list($dir, $st) = $world('person');
harness_remove_tree($dir . '/php8.5');
$st['automatic'] = array();
$mine = array('tree_lines' => array('php8.5' => $a1));
$r = $go($st, 0, $dir, $open, $mine + $making($b2, $dir));
$r = $go($r['state'], 600, $dir, $all, $mine + array('withdraw_requests' => array('php8.5' => $b2['version'])));
$r = $go($r['state'], 1200, $dir, $all, $mine);
check($v(end($issued)['lines']) === array($a1['version']) && $r['state']['automatic'] === array(), 'back to a person\'s fix: offered by the release, not held by the runner too', json_encode($r['state']['automatic']));
$r = $go($r['state'], 86400, $dir, $asks(array(), array($A)));
check(end($issued)['lines'] === array(), '  so it goes when the person takes it out of the release', $r['message']);

// What a retired build took the place of is no build to go back to.
list($dir, $st) = $world('old');
$st['before'] = array('php8.5' => $fix(0, $A));
$st['automatic'] = array(); $st['wide_lines'] = array();
$channel['set'] = PackageFixChannel::setHash(array(), array());
$r = $go($st, 0, $dir, $open, $making($b2, $dir));
$nodes = array($holder(7, 'wd5', $b2['version'], $now + 7 * 3600));
$r = $go($r['state'], 60, $dir, $all);
$r = $go($r['state'], 7 * 3600, $dir, $all);
$r = $go($r['state'], 8 * 3600, $dir, $all, array('withdraw_requests' => array('php8.5' => $b2['version'])));
check(end($issued)['wide'] === true && end($issued)['lines'] === array(), 'with no build on every machine before it, none comes back', $r['message']);

// A recipe a withdrawn build left behind.
list($dir, $st) = $world('left');
$r = $go(array('withdrawn' => array('php8.5' => array($a1['version'])), 'wide_withdrawn' => array('php8.5' => array($a1['version'])), 'wide_lines' => array()), 0, $dir, $open, $making($b2, $dir));
check($started_from === '', 'the recipe a withdrawn build left is no start for the next one', (string)$started_from);

harness_finish();
