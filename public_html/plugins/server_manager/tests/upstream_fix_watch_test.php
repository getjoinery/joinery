<?php
/** @joinery-test
 * name: upstream_fix_watch
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * The watch for security fixes upstream has shipped and Ubuntu has not
 * (specs/package_fixes_ahead_of_ubuntu.md WP5), against fixture feeds: Ubuntu's
 * tracker (its package listing and its per-CVE answer) and PHP's advisories.
 * Nothing here reaches the network or the database: the watch folds each
 * look into a state, and the two incidents are read from that state.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/upstream_fix_watch_test.php
 *
 * @version 1.6 - a hole a build of ours carried is asked for again, however old, when a later one lacks it
 * @version 1.5 - each failed fix is a part of the incident
 * @version 1.4 - the incident says what the runner does about each fix, and is a warning when nothing needs anyone (B9)
 * @version 1.3 - a package no longer watched leaves the stored state
 * @version 1.2 - ImageMagick is not watched
 * @version 1.1 - OpenSSL's CVE records: its rating, and the fix commits they name, kept in the state
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$now = strtotime('2026-11-20 03:00:00 UTC');
$day = 86400;
$iso = function ($t) { return gmdate('Y-m-d\TH:i:s', $t); };

// --- Ubuntu's tracker, as fixtures ------------------------------------------------
// $open[source] = list of CVEs open on resolute; $cve_status[cve][source] = [status, version].
$open = array();
$cve_status = array();
$down = array();
$cve = function ($id, $status, $priority, $published, $severity = '') {
	$c = array('id' => $id, 'priority' => $priority, 'published' => $published, 'packages' => array());
	if ($severity !== '') {
		$c['impact'] = array('baseMetricV4' => array('cvssV4' => array('baseSeverity' => strtoupper($severity))));
	}
	$c['_status'] = $status;
	return $c;
};
$fetch = function ($url) use (&$open, &$cve_status, &$down) {
	if (preg_match('~cves\.json\?package=([^&]+)&limit=(\d+)&offset=(\d+)~', $url, $m)) {
		$source = rawurldecode($m[1]);
		if (in_array($source, $down, true)) { return null; }
		$list = array();
		foreach ($open[$source] ?? array() as $c) {
			$st = $c['_status'];
			unset($c['_status']);
			$c['packages'] = array(array('name' => $source, 'statuses' => array(array('release_codename' => 'resolute', 'status' => $st, 'description' => ''))));
			$list[] = $c;
		}
		$page = array_slice($list, (int)$m[3], (int)$m[2]);
		return json_encode(array('cves' => $page, 'offset' => (int)$m[3], 'limit' => (int)$m[2], 'total_results' => count($list)));
	}
	if (preg_match('~/cves/(CVE-[0-9-]+)\.json~', $url, $m)) {
		$packages = array();
		foreach ($cve_status[$m[1]] ?? array() as $source => $st) {
			$packages[] = array('name' => $source, 'statuses' => array(array('release_codename' => 'resolute', 'status' => $st[0], 'description' => $st[1])));
		}
		return json_encode(array('id' => $m[1], 'priority' => 'medium', 'packages' => $packages));
	}
	return null;
};
$tracker = new UbuntuCveTracker($fetch);
// PHP's advisories, as GitHub lists them.
$php_advisories = array();
$php_down = false;
$php = new UpstreamAdvisoryPhp(function ($url) use (&$php_advisories, &$php_down) {
	return $php_down ? null : json_encode($php_advisories);
});
$advisory = function ($cve, $severity, $patched) {
	return array('ghsa_id' => 'GHSA-x', 'cve_id' => $cve, 'severity' => $severity, 'html_url' => 'https://github.com/php/php-src/security/advisories/GHSA-x',
		'vulnerabilities' => array(array('patched_versions' => $patched)));
};
$look = function ($recipes = array(), $nodes = array(), $state = array(), $at = null) use ($tracker, $php, &$now) {
	return UpstreamFixWatch::check($state, $tracker, array($php), $recipes, $nodes, $at ?? $now);
};

section('PHP\'s 19 November release, as it stood on the 20th');

$open['php8.5'] = array(
	// PHP rated critical; Ubuntu's day-one priority is its triage default.
	$cve('CVE-2026-129289', 'needs-triage', 'medium', $iso($now - $day)),
	$cve('CVE-2026-115560', 'needs-triage', 'medium', $iso($now - $day)),
	// Medium by PHP: waits for Ubuntu (Q1).
	$cve('CVE-2026-15353', 'needs-triage', 'medium', $iso($now - $day)),
	// No advisory from PHP: not known whether upstream fixed it.
	$cve('CVE-2026-129999', 'needs-triage', 'medium', $iso($now - $day)),
	// Years old and deferred: not what the watch is for.
	$cve('CVE-2024-1111', 'deferred', 'high', $iso($now - 400 * $day), 'high'),
);
$php_advisories = array(
	$advisory('CVE-2026-129289', 'critical', '8.2.36, 8.3.37, 8.4.28, 8.5.13'),
	$advisory('CVE-2026-115560', 'critical', '8.5.13'),
	$advisory('CVE-2026-15353', 'medium', '8.5.13'),
);
$state = $look();
$u = $state['sources']['php8.5']['unfixed'];
check(($u['CVE-2026-129289']['rating'] ?? '') === 'critical' && ($u['CVE-2026-129289']['rated_by'] ?? '') === 'PHP',
	'a CVE Ubuntu rates medium at triage, PHP critical: rated critical, by PHP', json_encode($u['CVE-2026-129289'] ?? null));
check(($u['CVE-2026-129289']['upstream_fixed'] ?? null) === true && ($u['CVE-2026-129289']['fixed_in'] ?? '') === '8.2.36, 8.3.37, 8.4.28, 8.5.13',
	'fixed upstream, with the releases that carry it, in order');
check(array_key_exists('upstream_fixed', $u['CVE-2026-129999'] ?? array()) && $u['CVE-2026-129999']['upstream_fixed'] === null,
	'no advisory from PHP: not known, never "not fixed" (reviewer2 G4)');
$c = UpstreamFixWatch::conclusions($state, $now);
check(array_column($c['build'], 'cve') === array('CVE-2026-115560', 'CVE-2026-129289'), 'the two critical ones are to build; medium and old ones are not',
	json_encode(array_column($c['build'], 'cve')));
check(array_column($c['unrated'], 'cve') === array('CVE-2026-129999'), 'one with no advisory and no rating is listed as not rated yet', json_encode(array_column($c['unrated'], 'cve')));
$fresh = array('last_run' => $now - 600);
check(IncidentSourceFixAheadOfUbuntu::from_state($state, $now, array(), $fresh) === null,
	'found and not tried yet, the runner ran ten minutes ago: no incident (the runner\'s email tells of it)');
check(IncidentSourceFixAheadOfUbuntu::from_state($state, $now, array(), array('last_run' => $now - 11 * 3600)) === null,
	'a run eleven hours long (several packages building on one processor): still no incident');
check(IncidentSourceFixAheadOfUbuntu::from_state($state, $now) === null, 'with no runner to judge: no incident');
$inc = IncidentSourceFixAheadOfUbuntu::from_state($state, $now, array(), array('last_run' => $now - 13 * 3600));
check(($inc['severity'] ?? '') === IncidentRecord::SEVERITY_CRITICAL
	&& ($inc['title'] ?? '') === 'Our build of PHP 8.5 (2 critical) failed: 2 security fixes Ubuntu has not shipped yet'
	&& strpos($inc['detail']['What happens'], 'Not tried: the automatic builder last finished a run 13 hours ago') === 0
	&& strpos($inc['detail']['What happens'], 'PHP 8.5: CVE-2026-115560, CVE-2026-129289') !== false,
	'not tried and no run finished in thirteen hours: critical, the builder is not running', json_encode($inc));
check(($inc['parts'] ?? null) === array('PHP 8.5 CVE-2026-115560', 'PHP 8.5 CVE-2026-129289'),
	'each failed fix is a part, so one that joins an ignored incident is news', json_encode($inc['parts'] ?? null));
$inc = IncidentSourceFixAheadOfUbuntu::from_state($state, $now, array(), array());
check(($inc['severity'] ?? '') === IncidentRecord::SEVERITY_CRITICAL && strpos($inc['detail']['What happens'], 'has never finished a run') !== false,
	'not tried and the runner has no record: critical, it never ran', json_encode($inc));
check(strpos($inc['detail']['Each fix'], 'CVE-2026-129289: PHP 8.5, critical (PHP\'s rating), fixed upstream in 8.2.36, 8.3.37, 8.4.28, 8.5.13; Ubuntu: needs-triage') !== false,
	'it names each CVE, its rating and who gave it, upstream\'s fix and Ubuntu\'s status', $inc['detail']['Each fix']);
check(strpos($inc['detail']['Packages'], 'PHP 8.5: 2 critical (CVE-2026-115560, CVE-2026-129289)') !== false, 'one plain line per package', $inc['detail']['Packages']);
$att = array('php8.5 CVE-2026-115560' => array('status' => 'waiting_release', 'release' => '8.5.13'),
	'php8.5 CVE-2026-129289' => array('status' => 'waiting_release', 'release' => '8.5.13'));
check(IncidentSourceFixAheadOfUbuntu::from_state($state, $now, $att, array()) === null, 'every fix waits for upstream\'s release: no incident');
$att['php8.5 CVE-2026-129289'] = array('status' => 'needs_person');
$inc = IncidentSourceFixAheadOfUbuntu::from_state($state, $now, $att, $fresh);
check(($inc['severity'] ?? '') === IncidentRecord::SEVERITY_CRITICAL
	&& strpos($inc['detail']['What happens'], "The build stopped, and a person is needed (Fleet Security says why):\nPHP 8.5: CVE-2026-129289") === 0,
	'one build stopped for a person: critical', json_encode($inc));
$att['php8.5 CVE-2026-129289'] = array('status' => 'built');
check(IncidentSourceFixAheadOfUbuntu::from_state($state, $now, $att, $fresh + array('automatic' => array('php8.5' => array('version' => '8.5.4-0ubuntu1.5+joinery1')))) === null,
	'one built and on its way, one waiting: no incident');
check(IncidentSourceFixAheadOfUbuntu::from_state($state, $now, $att, $fresh + array('automatic' => array('php8.5' => array('version' => '8.5.4-0ubuntu1.5+joinery2', 'cves' => 'CVE-2026-129289')),
	'withdrawn' => array('php8.5' => array('8.5.4-0ubuntu1.5+joinery1')))) === null, 'an earlier build pulled back, a newer one on its way: no incident');
$inc = IncidentSourceFixAheadOfUbuntu::from_state($state, $now, $att, $fresh + array('automatic' => array(), 'withdrawn' => array('php8.5' => array('8.5.4-0ubuntu1.5+joinery1'))));
check(($inc['severity'] ?? '') === IncidentRecord::SEVERITY_CRITICAL && strpos($inc['detail']['What happens'], "Built, then pulled back after it failed on the test servers") === 0
	&& strpos($inc['detail']['What happens'], 'PHP 8.5: CVE-2026-129289') !== false,
	'built, pulled back from the test servers, none since: critical', json_encode($inc));
$inc = IncidentSourceFixAheadOfUbuntu::from_state($state, $now);
check(IncidentSourceFixAheadOfUbuntu::package_name('postgresql-18') === 'PostgreSQL 18' && IncidentSourceFixAheadOfUbuntu::package_name('glibc') === 'the C library (glibc)'
	&& IncidentSourceFixAheadOfUbuntu::package_name('apache2') === 'Apache' && IncidentSourceFixAheadOfUbuntu::package_name('weird') === 'weird',
	'packages go by the names people know them by');
check(new IncidentSourceFixAheadOfUbuntu() instanceof IncidentSourceQuiet, 'the incident is quiet: the runner tells what is new, once');

section('A source no driver reads: NVD and Ubuntu past triage');

$open['postgresql-18'] = array(
	$cve('CVE-2026-7001', 'needs-triage', 'medium', $iso($now - 2 * $day), 'high'),
	$cve('CVE-2026-7002', 'needed', 'high', $iso($now - 2 * $day)),
	$cve('CVE-2026-7003', 'needed', 'low', $iso($now - 2 * $day), 'medium'),
	$cve('CVE-2026-7004', 'needs-triage', 'medium', $iso($now - 3600)),
);
$state = $look();
$u = $state['sources']['postgresql-18']['unfixed'];
check($u['CVE-2026-7001']['rating'] === 'high' && $u['CVE-2026-7001']['rated_by'] === 'NVD', 'NVD\'s high (as the tracker mirrors it) counts');
check($u['CVE-2026-7002']['rating'] === 'high' && $u['CVE-2026-7002']['rated_by'] === 'Ubuntu', 'Ubuntu\'s priority past triage counts');
check($u['CVE-2026-7003']['rating'] === 'medium' && $u['CVE-2026-7003']['rated_by'] === 'NVD', 'the highest of the ratings wins');
check($u['CVE-2026-7004']['rating'] === '' && $u['CVE-2026-7004']['upstream_fixed'] === null, 'in triage with no NVD score: unrated; upstream not known');
$c = UpstreamFixWatch::conclusions($state, $now);
check(in_array('CVE-2026-7001', array_column($c['build'], 'cve'), true) && in_array('CVE-2026-7002', array_column($c['build'], 'cve'), true)
	&& !in_array('CVE-2026-7003', array_column($c['build'], 'cve'), true), 'high from either is to build; medium waits for Ubuntu');
check(in_array('CVE-2026-7004', array_column($c['unrated'], 'cve'), true), 'the unrated one is listed as not rated yet', json_encode(array_column($c['unrated'], 'cve')));

section('Only the unrated: no incident');

$open['php8.5'] = array();
$open['postgresql-18'] = array($cve('CVE-2026-7004', 'needs-triage', 'medium', $iso($now - 3600)));
$state = $look();
check(count(UpstreamFixWatch::conclusions($state, $now)['unrated']) === 1 && IncidentSourceFixAheadOfUbuntu::from_state($state, $now, array(), array()) === null,
	'one not rated yet and nothing to build: no incident');

section('Covered by a recipe, or released by Ubuntu: nothing to build');

$open['php8.5'] = array($cve('CVE-2026-129289', 'needs-triage', 'medium', $iso($now - $day)), $cve('CVE-2026-115560', 'needs-triage', 'medium', $iso($now - $day)));
$open['postgresql-18'] = array();
$recipe = array('php8.5' => array('source' => 'php8.5', 'version' => '8.5.4-0ubuntu1.5+joinery1', 'ubuntu_base' => '8.5.4-0ubuntu1.5',
	'cves' => 'CVE-2026-129289 CVE-2026-115560'));
$cve_status['CVE-2026-129289'] = array('php8.5' => array('needs-triage', ''));
$cve_status['CVE-2026-115560'] = array('php8.5' => array('needs-triage', ''));
$state = $look($recipe);
check(UpstreamFixWatch::conclusions($state, $now)['build'] === array() && IncidentSourceFixAheadOfUbuntu::from_state($state, $now) === null,
	'an active recipe carries both: the incident clears');
check(IncidentSourcePackageFixUbuntuNewer::from_state($state, $now) === null, 'Ubuntu has released neither: no recipe warning');
$open['php8.5'] = array();
$state = $look();
check(IncidentSourceFixAheadOfUbuntu::from_state($state, $now) === null, 'the tracker shows them released (gone from the open list): it clears');

section('Ubuntu catches up with a recipe');

$cve_status['CVE-2026-129289'] = array('php8.5' => array('released', '8.5.4-0ubuntu1.6'));
$state = $look($recipe);
$inc = IncidentSourcePackageFixUbuntuNewer::from_state($state, $now);
check(($inc['severity'] ?? '') === IncidentRecord::SEVERITY_WARNING && strpos($inc['title'], 'Ubuntu\'s newer php8.5 lacks fixes ours has: rebuild ours on it') !== false,
	'one of two released: rebuild on Ubuntu\'s build', $inc['title'] ?? 'none');
check(strpos($inc['detail']['What happened'], '(8.5.4-0ubuntu1.6), but it does not have 1 fix ours has (CVE-2026-115560)') !== false, 'naming the build and the CVE it lacks', $inc['detail']['What happened']);
$cve_status['CVE-2026-115560'] = array('php8.5' => array('released', '8.5.4-0ubuntu1.6'));
$nodes = array(
	array('id' => 1, 'name' => 'a', 'fixes' => array(array('source' => 'php8.5', 'version' => '8.5.4-0ubuntu1.5+joinery1', 'installed' => true,
		'handed_back' => '8.5.4-0ubuntu1.6', 'ubuntu_lacks' => null, 'ahead_of_build' => null, 'source_refused' => false))),
	array('id' => 2, 'name' => 'b', 'fixes' => array(array('source' => 'php8.5', 'version' => '8.5.4-0ubuntu1.5+joinery1', 'installed' => true,
		'handed_back' => null, 'ubuntu_lacks' => array('version' => '8.5.4-0ubuntu1.6', 'cves' => array('CVE-2026-115560')), 'ahead_of_build' => null, 'source_refused' => false))),
);
$state = $look($recipe, $nodes);
$inc = IncidentSourcePackageFixUbuntuNewer::from_state($state, $now);
check(strpos($inc['title'] ?? '', 'php8.5 lacks fixes ours has: rebuild') !== false && strpos($inc['title'], 'retire') === false,
	'both released by the tracker, but a machine read Ubuntu\'s build lacking one: rebuild, never retire (owner Q6)', $inc['title'] ?? 'none');
check(strpos($inc['detail']['What happened'], 'does not have 1 fix ours has (CVE-2026-115560)') !== false
	&& strpos($inc['detail']['What happened'], '1 server is staying on ours for this reason; 1 switched to Ubuntu\'s') !== false,
	'naming the CVE the machine found missing, and what the machines say', $inc['detail']['What happened']);
$state = $look($recipe, array($nodes[0]));
$inc = IncidentSourcePackageFixUbuntuNewer::from_state($state, $now);
check(($inc['title'] ?? '') === 'Ubuntu now ships our fixes for php8.5: retire our build', 'both released and no machine holding: retire it', $inc['title'] ?? 'none');
check(strpos($inc['detail']['What happened'], '1 server has checked Ubuntu\'s package and switched to it; none is still on ours.') !== false
	&& strpos($inc['detail']['What happened'], 'No server is exposed.') !== false && strpos($inc['detail']['What happened'], 'tracker') === false,
	'saying what the machines did, that nothing is exposed, and nothing about the tracker when it agrees', $inc['detail']['What happened']);
check(IncidentSourcePackageFixUbuntuNewer::from_state($state, $now, array('php8.5' => '8.5.4-0ubuntu1.5+joinery1')) === null,
	'a build the runner made retires itself: nothing is raised for it');
check(IncidentSourcePackageFixUbuntuNewer::from_state($state, $now, array('php8.5' => 'some-other-version')) !== null,
	'a person\'s recipe at another version is still theirs to retire');
// openssl 3.5.5-1ubuntu3.8, 2026-12-04: every machine read Ubuntu's build and
// took it while the tracker still showed most of the fixes as needed.
$cve_status['CVE-2026-115560'] = array('php8.5' => array('needed', ''));
$open_before = $open['php8.5'];
$open['php8.5'] = array($cve('CVE-2026-115560', 'needed', 'medium', $iso($now - $day)));
$state = $look($recipe, array($nodes[0]));
$r = UpstreamFixWatch::conclusions($state, $now)['recipes'][0] ?? array();
check(($r['action'] ?? '') === 'retire' && ($r['missing'] ?? null) === array() && ($r['tracker_behind'] ?? null) === array('CVE-2026-115560'),
	'a machine handed back and none holds, the tracker still says needed: retire, the tracker is behind', json_encode($r));
$inc = IncidentSourcePackageFixUbuntuNewer::from_state($state, $now);
check(strpos($inc['title'] ?? '', 'retire our build') !== false && strpos($inc['title'], 'rebuild') === false
	&& strpos($inc['detail']['What happened'], 'has not marked 1 of them fixed yet (CVE-2026-115560)') !== false,
	'and the notice says so, naming the CVE the tracker trails on', $inc['detail']['What happened'] ?? 'none');
$cve_status['CVE-2026-129289'] = array('php8.5' => array('needs-triage', ''));
$state = $look($recipe, array($nodes[0]));
$r = UpstreamFixWatch::conclusions($state, $now)['recipes'][0] ?? array();
check(($r['action'] ?? '') === 'retire' && ($r['newest'] ?? '') === '8.5.4-0ubuntu1.6',
	'the tracker shows nothing released at all: the build the machine took is the newer build', json_encode($r));
check(isset($state['verified']['php8.5 CVE-2026-115560']) && $state['verified']['php8.5 CVE-2026-115560'] === '8.5.4-0ubuntu1.6',
	'the check keeps the CVEs a machine read in Ubuntu\'s build as verified', json_encode($state['verified'] ?? null));
$gone = $look(array(), array(), $state);
check(isset($gone['verified']['php8.5 CVE-2026-115560']) && UpstreamFixWatch::conclusions($gone, $now)['build'] === array(),
	'with the recipe retired and the tracker still behind, it stays verified and is not asked for');
$open['php8.5'] = array();
$gone = $look(array(), array(), $gone);
check($gone['verified'] === array(), 'once the tracker shows it fixed (gone from the open list), the record is dropped');
$open['php8.5'] = $open_before;
$state = $look($recipe, $nodes);
check((UpstreamFixWatch::conclusions($state, $now)['recipes'][0]['action'] ?? '') === 'rebuild',
	'one machine handed back but another holds: rebuild, a machine that found a fix missing is never overruled');
$cve_status['CVE-2026-115560'] = array('php8.5' => array('needs-triage', ''));
$cve_status['CVE-2026-129289'] = array('php8.5' => array('needs-triage', ''));
$state = $look($recipe, array($nodes[1]));
$inc = IncidentSourcePackageFixUbuntuNewer::from_state($state, $now);
check(strpos($inc['title'] ?? '', 'rebuild') !== false && strpos($inc['detail']['What happened'], '(8.5.4-0ubuntu1.6), but it does not have') !== false,
	'the tracker shows nothing released, but a machine holds because Ubuntu\'s newer build lacks a CVE: rebuild', $inc['title'] ?? 'none');
$rebuilt = array('php8.5' => array('source' => 'php8.5', 'version' => '8.5.4-0ubuntu1.6+joinery1', 'ubuntu_base' => '8.5.4-0ubuntu1.6',
	'cves' => 'CVE-2026-115560'));
$cve_status['CVE-2026-115560'] = array('php8.5' => array('needs-triage', ''));
$state = $look($rebuilt, array());
check(IncidentSourcePackageFixUbuntuNewer::from_state($state, $now) === null, 'rebuilt on Ubuntu\'s newest build: the warning clears');

section('A recipe\'s CVE is asked about alone only when nothing read already says');

$asked = array();
$counting = new UbuntuCveTracker(function ($url) use ($fetch, &$asked) {
	if (preg_match('~/cves/(CVE-[0-9-]+)\.json~', $url, $m)) { $asked[] = $m[1]; }
	return $fetch($url);
});
$open['php8.5'] = array($cve('CVE-2026-129289', 'needed', 'medium', $iso($now - $day)));
$cve_status['CVE-2026-129289'] = array('php8.5' => array('needed', ''));
$cve_status['CVE-2026-115560'] = array('php8.5' => array('released', '8.5.4-0ubuntu1.6'));
$first = UpstreamFixWatch::check(array(), $counting, array($php), $recipe, array(), $now);
check($asked === array('CVE-2026-115560'), 'first look: the open one comes from the listing, only the other is asked', json_encode($asked));
check(($first['recipes']['php8.5']['cves']['CVE-2026-129289']['status'] ?? '') === 'needed'
	&& ($first['recipes']['php8.5']['cves']['CVE-2026-115560']['status'] ?? '') === 'released',
	'and both carry their status', json_encode($first['recipes']['php8.5']['cves'] ?? null));
$asked = array();
$second = UpstreamFixWatch::check($first, $counting, array($php), $recipe, array(), $now + 3600);
check($asked === array() && $second['recipes'] === $first['recipes'], 'an hour later nothing is asked: released stays released', json_encode($asked));
$open['php8.5'] = array();
$cve_status['CVE-2026-129289'] = array('php8.5' => array('released', '8.5.4-0ubuntu1.7'));
$asked = array();
$third = UpstreamFixWatch::check($second, $counting, array($php), $recipe, array(), $now + 7200);
check($asked === array('CVE-2026-129289') && ($third['recipes']['php8.5']['cves']['CVE-2026-129289']['version'] ?? '') === '8.5.4-0ubuntu1.7',
	'one gone from the open listing is asked, and its release is read', json_encode(array($asked, $third['recipes']['php8.5']['cves'] ?? null)));
$cve_status['CVE-2026-129289'] = array('php8.5' => array('needs-triage', ''));
$cve_status['CVE-2026-115560'] = array('php8.5' => array('needs-triage', ''));

section('The tracker cannot be read');

$open['php8.5'] = array($cve('CVE-2026-129289', 'needs-triage', 'medium', $iso($now - $day)));
$state = $look();
$down = array('php8.5');
$state2 = $look(array(), array(), $state, $now + 3600);
check($state2['sources']['php8.5']['unfixed'] === $state['sources']['php8.5']['unfixed'] && $state2['sources']['php8.5']['error'] !== ''
	&& $state2['sources']['php8.5']['checked_at'] === $now, 'it keeps the last answer, says it could not read the tracker, and since when');
check(UpstreamFixWatch::conclusions($state2, $now + 3600)['build'] !== array(), 'the last answer still says what to build');
$open['php8.5'] = array();
$state = $look();
$state3 = $look(array(), array(), $state, $now + 7 * 3600);
$inc = IncidentSourceFixAheadOfUbuntu::from_state($state3, $now + 7 * 3600);
check(($inc['severity'] ?? '') === IncidentRecord::SEVERITY_WARNING && strpos($inc['title'], 'Ubuntu\'s CVE tracker for php8.5 not read in six hours') !== false,
	'unread for over six hours, with nothing else to say: a warning', $inc['title'] ?? 'none');
$down = array();

section('PHP\'s advisories cannot be read (reviewer2 G4)');

$open['php8.5'] = array($cve('CVE-2026-129289', 'needs-triage', 'medium', $iso($now - $day)));
$state = $look();
check(count(UpstreamFixWatch::conclusions($state, $now)['build']) === 1, 'read: the critical one is to build');
$php_down = true;
$state = $look(array(), array(), $state, $now + 3600);
check($state['drivers']['PHP']['error'] !== '' && count(UpstreamFixWatch::conclusions($state, $now + 3600)['build']) === 1,
	'unread an hour later: the last good answer holds');
$state = $look(array(), array(), $state, $now + 8 * 3600);
$inc = IncidentSourceFixAheadOfUbuntu::from_state($state, $now + 8 * 3600, array('php8.5 CVE-2026-129289' => array('status' => 'needs_person')), array('last_run' => $now + 8 * 3600));
check(($inc['severity'] ?? '') === IncidentRecord::SEVERITY_CRITICAL, 'still unread after eight hours, its build stopped for a person: still critical');
$open['php8.5'] = array();
$state = $look(array(), array(), $state, $now + 9 * 3600);
$inc = IncidentSourceFixAheadOfUbuntu::from_state($state, $now + 9 * 3600);
check(strpos($inc['title'] ?? '', 'PHP\'s own advisories not read in six hours') !== false, 'with nothing else to say, the blind warning names the advisories', $inc['title'] ?? 'none');
$php_down = false;

section('A raised CVE stays raised past the 30 days (reviewer2 G8)');

$open['php8.5'] = array($cve('CVE-2026-129289', 'needs-triage', 'medium', $iso($now - 29 * $day)));
$state = $look();
check(count(UpstreamFixWatch::conclusions($state, $now)['build']) === 1, 'day 29: raised');
$state = $look(array(), array(), $state, $now + 3 * $day);
check(count(UpstreamFixWatch::conclusions($state, $now + 3 * $day)['build']) === 1, 'day 32, still unfixed and uncovered: still raised');
$carries = array('php8.5' => array('source' => 'php8.5', 'version' => '8.5.4-0ubuntu1.5+joinery1', 'ubuntu_base' => '8.5.4-0ubuntu1.5', 'cves' => 'CVE-2026-129289'));
$ours = $look($carries, array(), $state, $now + 40 * $day);
$ours = $look($carries, array(), $ours, $now + 41 * $day);
check(UpstreamFixWatch::conclusions($ours, $now + 41 * $day)['build'] === array(), 'a build of ours carries it: not asked for');
$without = array('php8.5' => array('cves' => 'CVE-2026-115560', 'version' => '8.5.4-0ubuntu1.5+joinery2') + $carries['php8.5']);
$ours = $look($without, array(), $ours, $now + 42 * $day);
check(array_column(UpstreamFixWatch::conclusions($ours, $now + 42 * $day)['build'], 'cve') === array('CVE-2026-129289'),
	'a later build of ours without it: asked for again, however old it is', json_encode($ours['raised']));
$advised = array('drivers' => array('A' => array('advisories' => array('CVE-2026-1' => array('fixed_in' => '', 'commits' => array(str_repeat('a', 40))))),
	'B' => array('advisories' => array('CVE-2026-1' => array('fixed_in' => '8.5.13', 'ids' => array('GHSA-x', 7))))));
check(UpstreamFixWatch::adviceFor($advised, 'CVE-2026-1') === array('fixed_in' => '8.5.13', 'ids' => array('GHSA-x'), 'commits' => array(str_repeat('a', 40)))
	&& UpstreamFixWatch::adviceFor($advised, 'CVE-2026-2') === array('fixed_in' => '', 'ids' => array(), 'commits' => array()), 'all the stored advisories say of a hole');
$open['php8.5'] = array();
$state = $look(array(), array(), $state, $now + 4 * $day);
$open['php8.5'] = array($cve('CVE-2026-129289', 'needs-triage', 'medium', $iso($now - 29 * $day)));
$state = $look(array(), array(), $state, $now + 5 * $day);
check(UpstreamFixWatch::conclusions($state, $now + 5 * $day)['build'] === array(), 'once released (gone from the open list) it is no longer raised; an old one is not raised again');
$open['php8.5'] = array();

section('OpenSSL\'s CVE records: its rating, and the commits they name');

$ossl_driver = new class extends UpstreamAdvisoryOpenssl {
	public $answer = null;
	public function __construct() { parent::__construct(function ($u) { return null; }); }
	public function advisories(): ?array { return $this->read = $this->answer; }
};
$sha35 = str_repeat('1a', 20);
$ossl_driver->answer = array('CVE-2026-84786' => array('rating' => 'high', 'fixed' => true, 'fixed_in' => '3.5.10, 4.0.4', 'url' => 'https://openssl-library.org/news/secadv/20261124.txt',
	'ids' => array(), 'commits' => array($sha35)));
$open['openssl'] = array($cve('CVE-2026-84786', 'needs-triage', 'medium', $iso($now - $day)));
$state = UpstreamFixWatch::check(array(), $tracker, array($php, $ossl_driver), array(), array(), $now);
$u = $state['sources']['openssl']['unfixed']['CVE-2026-84786'] ?? array();
check(($u['rating'] ?? '') === 'high' && ($u['rated_by'] ?? '') === 'OpenSSL' && ($u['fixed_in'] ?? '') === '3.5.10, 4.0.4' && ($state['sources']['openssl']['driver'] ?? '') === 'OpenSSL',
	'rated by OpenSSL, with its fixed releases', json_encode($u));
check(UpstreamFixWatch::commitsFor($state, 'CVE-2026-84786') === array($sha35), 'the commits it names are kept in the state, for the recipe writer');
$ossl_driver->answer = null;
$state = UpstreamFixWatch::check($state, $tracker, array($php, $ossl_driver), array(), array(), $now + 3600);
check($state['drivers']['OpenSSL']['error'] !== '' && UpstreamFixWatch::commitsFor($state, 'CVE-2026-84786') === array($sha35), 'records that cannot be read keep the last good answer, commits too');
$open['openssl'] = array();

section('What is watched, and the task');

$state = $look(array('libpng1.6' => array('source' => 'libpng1.6', 'version' => '1.6.50-1ubuntu1+joinery1', 'ubuntu_base' => '1.6.50-1ubuntu1', 'cves' => 'CVE-2026-9000')));
check(array_keys($state['sources']) === array('apache2', 'curl', 'glibc', 'libpng1.6', 'libxml2', 'openssh', 'openssl', 'php8.5', 'postfix', 'postgresql-18'),
	'every source the nodes run, and any with an active recipe', implode(',', array_keys($state['sources'])));
$gone = array('checked_at' => $now - $day, 'error' => '', 'unfixed' => array('CVE-2026-116149' => array('status' => 'needs-triage', 'rating' => 'high',
	'rated_by' => 'NVD', 'upstream_fixed' => true, 'fixed_in' => '', 'advisory' => '', 'published' => $iso($now - $day))));
$stale = $look(array(), array(), array('sources' => array('imagemagick' => $gone)));
check(!isset($stale['sources']['imagemagick']) && isset($stale['sources']['php8.5']),
	'a package no longer watched, with no recipe, leaves the stored state', implode(',', array_keys($stale['sources'])));
check(!in_array('imagemagick', array_column(UpstreamFixWatch::conclusions($stale, $now)['build'], 'source'), true), 'and nothing is built for it');
$r = UpstreamFixWatch::run(array('tracker' => $tracker, 'drivers' => array($php), 'recipes' => array(), 'nodes' => array(), 'now' => $now, 'save' => false));
check($r['status'] === 'success' && strpos($r['message'], 'CVEs to build ahead of Ubuntu') !== false, 'the task\'s run reports what it found', $r['message']);
// A tracker read missed this hour is said but does not fail the run; past six hours it does.
$fresh = $look();
$fresh['sources']['openssh']['checked_at'] = $now - 3600;
harness_set_setting_mem(UpstreamFixWatch::STATE_SETTING, json_encode($fresh));
$down = array('openssh');
$r = UpstreamFixWatch::run(array('tracker' => $tracker, 'drivers' => array($php), 'recipes' => array(), 'nodes' => array(), 'now' => $now, 'save' => false));
check($r['status'] === 'success' && strpos($r['message'], 'not read this hour, last answer kept: openssh') !== false,
	'one missed hour of the tracker keeps the last answer and does not fail the run', $r['message']);
$fresh['sources']['openssh']['checked_at'] = $now - 7 * 3600;
harness_set_setting_mem(UpstreamFixWatch::STATE_SETTING, json_encode($fresh));
$r = UpstreamFixWatch::run(array('tracker' => $tracker, 'drivers' => array($php), 'recipes' => array(), 'nodes' => array(), 'now' => $now, 'save' => false));
check($r['status'] === 'error' && strpos($r['message'], 'not read in six hours: openssh') !== false,
	'unread for over six hours, the run fails and says so', $r['message']);
$down = array();
check(class_exists('WatchUpstreamSecurityFixes') || is_file(__DIR__ . '/../tasks/WatchUpstreamSecurityFixes.php'), 'the task is shipped');
$task = json_decode((string)file_get_contents(__DIR__ . '/../tasks/WatchUpstreamSecurityFixes.json'), true);
check(($task['default_frequency'] ?? '') === 'hourly' && ($task['activate_on_install'] ?? false) === true, 'hourly, on from install');

harness_finish();
