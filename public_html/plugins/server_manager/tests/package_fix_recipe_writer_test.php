<?php
/** @joinery-test
 * name: package_fix_recipe_writer
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/plugins/server_manager/includes/PackageFixRecipeWriter.php, public_html/plugins/server_manager/includes/UpstreamFixFinder.php, maintenance_scripts/install_tools/fixes/build.sh, maintenance_scripts/install_tools/fixes/UPSTREAMS]
 */
/**
 * The automatic recipe writer (specs/package_fixes_automatic.md WP3, WP4),
 * with a fake Ubuntu source and a fake finder, all in scratch: a person's
 * recipe as the start, a patch that applies and one that does not, patches
 * that need the one before them, the revision bump, an unchanged rerun, a new
 * Ubuntu base, upstream's release when nothing applies, and build.sh's own
 * RECIPE checks run on what it wrote.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/package_fix_recipe_writer_test.php
 *
 * @version 1.6 - no build quietly lacks a hole the one on offer closes: carried over, in Ubuntu's build, found again, or nothing written
 * @version 1.5 - a person's recipe whose build was withdrawn is no starting point
 * @version 1.4 - a fix the release Ubuntu's build is on already carries is in_ubuntu
 * @version 1.3 - a fix in a release upstream has not tagged yet waits
 * @version 1.2 - an unchanged recipe at a withdrawn revision is written again above it
 * @version 1.1 - the fix commits upstream's advisory names reach the finder
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$scratch = harness_scratch_dir('package_fix_recipe_writer');
$base = '8.5.4-0ubuntu1.6';
$sha = hash('sha256', 'a fake .dsc');

// Ubuntu's unpacked source, as the build root would leave it.
$tree = $scratch . '/tree';
mkdir($tree . '/src', 0700, true);
mkdir($tree . '/debian', 0700, true);
$a_c = "line1\nline2\nline3\nline4\nline5\nline6\nline7\nline8\n";
file_put_contents($tree . '/src/a.c', $a_c);
file_put_contents($tree . '/debian/control', "Source: php8.5\n\nPackage: php8.5-common\nArchitecture: any\n");
$provided = 0;
$provider = function ($source, $version, $out) use ($tree, $sha, &$provided) {
	$provided++;
	return array('dsc_sha256' => $sha, 'tree' => $tree);
};

// A unified diff of one file, as upstream's commit would carry it.
$diff = function (string $rel, string $old, string $new) use ($scratch) {
	file_put_contents($scratch . '/old', $old);
	file_put_contents($scratch . '/new', $new);
	exec('diff -u --label ' . escapeshellarg($old === '' ? '/dev/null' : 'a/' . $rel) . ' --label ' . escapeshellarg('b/' . $rel) . ' '
		. escapeshellarg($scratch . '/old') . ' ' . escapeshellarg($scratch . '/new'), $o);
	return "diff --git a/{$rel} b/{$rel}\n" . implode("\n", $o) . "\n";
};
$commit = function (string $sha, string $subject, string $diff) {
	return array('sha' => $sha, 'url' => 'https://github.com/php/php-src/commit/' . $sha, 'subject' => $subject,
		'patch' => "From {$sha} Mon Sep 17 00:00:00 2001\nSubject: [PATCH] {$subject}\n\n---\n" . $diff);
};
$sha1 = str_repeat('1', 40);
$patched = function (array $lines) use ($a_c) {
	$l = explode("\n", $a_c);
	foreach ($lines as $i => $v) { $l[$i - 1] = $v; }
	return implode("\n", $l);
};
// Commits by CVE, as the finder answers.
$found = array(
	'CVE-2026-1001' => array($commit(str_repeat('a', 40), 'Fix one', $diff('src/a.c', $a_c, $patched(array(2 => 'line2 fixed'))))),
	'CVE-2026-1002' => array($commit(str_repeat('b', 40), 'Fix two', $diff('src/a.c', str_replace('line3', 'lineX', $a_c), str_replace('line3', 'lineY', $a_c)))),
	'CVE-2026-1003' => array(
		$commit(str_repeat('c', 40), 'Add d', $diff('src/d.c', '', "int d = 1;\n")),
		$commit(str_repeat('d', 40), 'Fix d', $diff('src/d.c', "int d = 1;\n", "int d = 2;\n")),
	),
);
$asked = array();
$asked_commits = array();
$finder = function ($source, $cve, $ctx) use (&$found, &$asked, &$asked_commits) {
	$asked[] = $cve . ' ' . $ctx['base_upstream'] . ' ' . $ctx['fixed_in'];
	$asked_commits[$cve] = $ctx['commits'] ?? null;
	return isset($found[$cve]) ? array('commits' => $found[$cve], 'reason' => '', 'fixed_version' => '8.5.13')
		: array('commits' => array(), 'reason' => 'no upstream commit names ' . $cve, 'fixed_version' => '8.5.13');
};

// The tree's fixes/: a person's php8.5 recipe on the same base, one patch.
$fixes = $scratch . '/fixes';
mkdir($fixes . '/php8.5/patches', 0700, true);
file_put_contents($fixes . '/php8.5/RECIPE', "state=active\nubuntu_source=php8.5 {$base}\ndsc_sha256={$sha}\nrevision=1\ncves=CVE-2026-129291\n"
	. "changelog_from=php8.5-common\ndate=2026-11-20\ntest=default\ntest_skip=ext/mysqli/tests ext/pdo_mysql/tests\n");
file_put_contents($fixes . '/php8.5/patches/0001-CVE-2026-129291.patch', "Description: a person's\nOrigin: https://github.com/php/php-src/commit/{$sha1}\n\n"
	. $diff('src/a.c', $a_c, $patched(array(7 => 'line7 person'))));
file_put_contents($fixes . '/UPSTREAMS', "source=php8.5 git=https://github.com/php/php-src.git tag=php-{v} line=2 ids=GHSA "
	. "release_url=https://www.php.net/distributions/php-{v}.tar.xz sig_url=https://www.php.net/distributions/php-{v}.tar.xz.asc\n"
	. "source=postgresql-18 git=https://git.postgresql.org/git/postgresql.git tag=REL_{major}_{minor} line=1 release_url= sig_url=\n");
$auto = $scratch . '/auto';
$opts = function (array $more = array()) use ($auto, $fixes, $provider, $finder, $base, $scratch) {
	return $more + array('ubuntu_version' => $base, 'auto_dir' => $auto, 'fixes_dir' => $fixes, 'source_dir' => $scratch . '/source',
		'provider' => $provider, 'finder' => $finder, 'date' => '2026-11-22', 'watch_state' => array());
};
$recipe_of = function ($source) use ($auto) { return (string)@file_get_contents($auto . '/' . $source . '/RECIPE'); };
$patch_names = function ($source) use ($auto) { return array_map('basename', glob($auto . '/' . $source . '/patches/*.patch') ?: array()); };

// build.sh's own RECIPE checks: in its test mode, with no source to fetch, a
// recipe it accepts stops only at the missing .dsc, after every check.
$build_sh = PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools/fixes/build.sh';
$build_checks = function ($dir) use ($build_sh, $scratch) {
	@mkdir($scratch . '/empty', 0700);
	@mkdir($scratch . '/buildwork', 0700);
	$cmd = 'FIX_BUILD_TEST=1 FIX_BUILD_SOURCE_DIR=' . escapeshellarg($scratch . '/empty') . ' FIX_BUILD_WORK_BASE=' . escapeshellarg($scratch . '/buildwork')
		. ' bash ' . escapeshellarg($build_sh) . ' ' . escapeshellarg($dir) . ' ' . escapeshellarg($scratch . '/out') . ' 2>&1';
	exec($cmd, $o, $code);
	return implode("\n", $o);
};

section('The first recipe: a person\'s as the start, one fix that applies, one that does not');

$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1001' => array('fixed_in' => '8.5.13', 'ids' => array('GHSA-aaaa-bbbb-cccc')), 'CVE-2026-1002' => array('fixed_in' => '8.5.13')), $opts());
check($r['status'] === 'written' && $r['revision'] === 2 && $r['version'] === $base . '+joinery2', 'written, one above the person\'s revision', json_encode($r));
check($r['carried'] === array('CVE-2026-129291', 'CVE-2026-1001'), 'it carries the person\'s CVE and the one that applied', implode(' ', $r['carried']));
check(array_keys($r['failed']) === array('CVE-2026-1002') && strpos($r['failed']['CVE-2026-1002'], 'does not apply cleanly') !== false, 'the one that does not apply is left out, and why', json_encode($r['failed']));
check($r['fallback'] === null, 'no fallback while something applied');
check($patch_names('php8.5') === array('0001-CVE-2026-129291.patch', '0002-CVE-2026-1001.patch'), 'the person\'s patch first, then the new one', implode(' ', $patch_names('php8.5')));
$p2 = (string)@file_get_contents($auto . '/php8.5/patches/0002-CVE-2026-1001.patch');
check(strpos($p2, "Origin: https://github.com/php/php-src/commit/" . str_repeat('a', 40) . "\n") !== false && PackageFixRecipeWriter::origin($p2) === 'https://github.com/php/php-src/commit/' . str_repeat('a', 40),
	'its header names the commit as Origin');
$rec = $recipe_of('php8.5');
foreach (array('state=active', "ubuntu_source=php8.5 {$base}", "dsc_sha256={$sha}", 'revision=2', 'cves=CVE-2026-129291 CVE-2026-1001', 'changelog_from=php8.5-common',
	'date=2026-11-22', 'test=default', 'test_skip=ext/mysqli/tests ext/pdo_mysql/tests', 'made_by=automatic') as $line) {
	check(preg_match('/^' . preg_quote($line, '/') . '$/m', $rec) === 1, "RECIPE: {$line}");
}
check(strpos($asked[0], 'CVE-2026-1001 8.5.4 8.5.13') === 0, 'the finder is asked from Ubuntu\'s base upstream version', $asked[0] ?? '');
check(is_file($fixes . '/php8.5/RECIPE') && strpos((string)file_get_contents($fixes . '/php8.5/RECIPE'), 'revision=1') !== false, 'the person\'s recipe is untouched');
$out = $build_checks($auto . '/php8.5');
check(strpos($out, "no php8.5_{$base}.dsc was fetched") !== false, 'build.sh accepts the recipe (it stops only at the missing source)', $out);
check(!glob($auto . '/.work-*') && !glob($auto . '/.php8.5.*'), 'no work folders left behind');

section('The fix commits upstream\'s advisory names reach the finder');

$c1 = str_repeat('e', 40);
$c2 = str_repeat('f', 40);
$watch = array('drivers' => array('OpenSSL' => array('error' => '', 'read_at' => 1, 'advisories' => array('CVE-2026-1001' => array('commits' => array($c1, 'junk')), 'CVE-2026-1002' => array('commits' => array($c2)))),
	'PHP' => array('error' => '', 'read_at' => 1, 'advisories' => array('CVE-2026-1001' => array('ids' => array('GHSA-x'))))));
check(UpstreamFixWatch::commitsFor($watch, 'CVE-2026-1001') === array($c1) && UpstreamFixWatch::commitsFor($watch, 'CVE-2026-9') === array(), 'the watch\'s stored advisories name them');
$asked_commits = array();
$wdir = $scratch . '/auto_commits';
PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1001' => array('fixed_in' => '8.5.13'), 'CVE-2026-1002' => array('fixed_in' => '8.5.13', 'commits' => array($c1))),
	$opts(array('auto_dir' => $wdir, 'watch_state' => $watch)));
check(($asked_commits['CVE-2026-1001'] ?? null) === array($c1), 'a CVE handed none: the watch\'s', json_encode($asked_commits));
check(($asked_commits['CVE-2026-1002'] ?? null) === array($c1), 'a CVE handed its commits: those', json_encode($asked_commits));
$asked = array();

section('A rerun, a floor, and fixes that need the patch before them');

$asked = array();
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1001' => array('fixed_in' => '8.5.13'), 'CVE-2026-1002' => array('fixed_in' => '8.5.13')), $opts());
check($r['status'] === 'unchanged' && $r['revision'] === 2, 'the same inputs again: unchanged', json_encode($r));
check(strpos($recipe_of('php8.5'), 'revision=2') !== false, 'and nothing rewritten');
check($asked === array('CVE-2026-1002 8.5.4 8.5.13'), 'only the CVE not yet carried is looked for again', implode(' | ', $asked));
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1001' => array('fixed_in' => '8.5.13'), 'CVE-2026-1002' => array('fixed_in' => '8.5.13')),
	$opts(array('withdrawn_revision' => 2)));
check($r['status'] === 'written' && $r['revision'] === 3 && strpos($recipe_of('php8.5'), 'revision=3') !== false,
	'the same inputs, but revision 2 was withdrawn: written again as 3 (live: a Try again on dev rebuilt the withdrawn +joinery2)', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1003' => array('fixed_in' => '8.5.13')), $opts(array('min_revision' => 5)));
check($r['status'] === 'written' && $r['revision'] === 6, 'above the caller\'s floor', json_encode($r));
check($r['carried'] === array('CVE-2026-129291', 'CVE-2026-1001', 'CVE-2026-1003'), 'the earlier automatic CVE is kept', implode(' ', $r['carried']));
check($patch_names('php8.5') === array('0001-CVE-2026-129291.patch', '0002-CVE-2026-1001.patch', '0003-CVE-2026-1003.patch', '0004-CVE-2026-1003-2.patch'),
	'two commits for one CVE, in order, the second applying on the first', implode(' ', $patch_names('php8.5')));
$out = $build_checks($auto . '/php8.5');
check(strpos($out, "no php8.5_{$base}.dsc was fetched") !== false, 'build.sh still accepts it', $out);

section('A new Ubuntu base');

$asked = array();
$r = PackageFixRecipeWriter::write('php8.5', array(), $opts(array('ubuntu_version' => '8.5.4-0ubuntu1.7')));
check($r['status'] === 'written' && $r['revision'] === 7 && $r['version'] === '8.5.4-0ubuntu1.7+joinery7', 'written on the new base', json_encode($r));
check($asked === array() && $r['carried'] === array('CVE-2026-129291', 'CVE-2026-1001', 'CVE-2026-1003'),
	'every CVE the last recipes carried is carried on by the patches we hold, with nothing looked for again', json_encode(array($asked, $r)));
check($patch_names('php8.5') === array('0001-CVE-2026-129291.patch', '0002-CVE-2026-1001.patch', '0003-CVE-2026-1003.patch', '0004-CVE-2026-1003-2.patch'),
	'the same patches, in the same order', implode(' ', $patch_names('php8.5')));
check(strpos($recipe_of('php8.5'), 'ubuntu_source=php8.5 8.5.4-0ubuntu1.7') !== false, 'its RECIPE names the new base');
check($r['failed'] === array() && $r['lost'] === array() && $r['fallback'] === null, 'nothing failed, nothing lost', json_encode($r));

section('A hole the build on offer closes is never left out without a word');

$next = '8.5.4-0ubuntu1.7';
// Ubuntu's next build: $files over the tree, and what its changelog says since 1.6.
$ubuntu_next = function (string $name, array $files, string $says) use ($scratch, $tree, $sha, $base, $next) {
	$dir = $scratch . '/next_' . $name;
	exec('cp -a ' . escapeshellarg($tree) . ' ' . escapeshellarg($dir));
	foreach ($files as $rel => $text) { file_put_contents($dir . '/' . $rel, $text); }
	file_put_contents($dir . '/debian/changelog', "php8.5 ({$next}) resolute-security; urgency=medium\n\n  * {$says}\n\n -- Ubuntu  Mon, 23 Nov 2026 10:00:00 +0000\n\n"
		. "php8.5 ({$base}) resolute-security; urgency=medium\n\n  * SECURITY UPDATE: older\n    - CVE-2026-1005\n\n -- Ubuntu  Mon, 02 Nov 2026 10:00:00 +0000\n");
	return function () use ($dir, $sha) { return array('dsc_sha256' => $sha, 'tree' => $dir); };
};
// An earlier automatic recipe on 1.6 with these holes, each with its own patch of a.c.
$long = array(
	'CVE-2026-1005' => array(2 => 'line2 checks its length first'),
	'CVE-2026-1006' => array(7 => 'line7 frees what it was given'),
);
$standing = function (string $name, array $cves, array $more = array(), array $extra = array()) use ($scratch, $base, $sha, $diff, $a_c, $patched, $long) {
	$dir = $scratch . '/auto_' . $name;
	mkdir($dir . '/php8.5/patches', 0700, true);
	file_put_contents($dir . '/php8.5/RECIPE', "state=active\nubuntu_source=php8.5 {$base}\ndsc_sha256={$sha}\nrevision=4\ncves=" . implode(' ', array_merge($cves, $extra))
		. "\nchangelog_from=php8.5-common\ndate=2026-11-20\ntest=default\nmade_by=automatic\n");
	$n = 0;
	foreach ($cves as $cve) {
		file_put_contents(sprintf('%s/php8.5/patches/%04d-%s.patch', $dir, ++$n, $cve), "Description: {$cve}\nOrigin: https://github.com/php/php-src/commit/"
			. hash('sha1', $cve) . "\n\n" . $diff('src/a.c', $a_c, $patched($long[$cve])));
	}
	foreach ($more as $file => $text) { file_put_contents($dir . '/php8.5/patches/' . $file, $text); }
	return $dir;
};
$no_person = $scratch . '/fixes_none';
mkdir($no_person, 0700);
copy($fixes . '/UPSTREAMS', $no_person . '/UPSTREAMS');
// The new fix: a file of its own, so it goes on whatever a.c looks like.
$found['CVE-2026-1007'] = array($commit(str_repeat('7', 40), 'Fix seven', $diff('src/seven.c', '', "int seven = 7;\n")));
$b = array('CVE-2026-1007' => array('fixed_in' => '8.5.14'));
// What a build of a recipe records of its patches: fixes/build.sh's own pick, run on the base they were made for.
$install = dirname(PathHelper::getAbsolutePath('')) . '/maintenance_scripts/install_tools';
$prints = function (string $recipe_dir, string $on) use ($install, $scratch) {
	$pick = 'set -euo pipefail; die() { echo "$*" >&2; exit 1; }; SRC="$2"; WORK="$3"; BASE_VERSION=base; PATCHES=("${@:4}"); '
		. 'eval "$(sed -n "/^# --- 2\\. /,/^# --- 2b\\. /p" "$1")"; '
		. 'for p in "${PATCHES[@]}"; do while IFS= read -r line; do printf "%s %s\\n" "$(basename "$p")" "$(printf %s "$line" | base64 -w0)"; done <<< "${FINGERPRINT[$(basename "$p")]}"; done';
	$work = $scratch . '/pick';
	@mkdir($work, 0700);
	$out = array();
	exec(implode(' ', array_map('escapeshellarg', array_merge(array('bash', '-c', $pick, 'pick', $install . '/fixes/build.sh', $on, $work), glob($recipe_dir . '/patches/*.patch')))) . ' 2>&1', $out, $code);
	if ($code !== 0) { throw new Exception('build.sh names no code of these patches: ' . implode(' ', $out)); }
	return array_map(function ($l) { list($name, $text) = explode(' ', $l, 2); return array($name, base64_decode($text)); }, $out);
};
// Those of $cves a server finds missing from a source, by install_package_fixes.sh's own words.
$server_misses = function (array $recorded, string $in, array $cves) use ($install, $scratch) {
	@mkdir($scratch . '/server', 0700);
	file_put_contents($scratch . '/server/FIXINFO', implode('', array_map(function ($p) { return 'fingerprint=' . $p[0] . ' ' . base64_encode($p[1]) . "\n"; }, $recorded)));
	$ask = 'eval "$(sed -n "/^normal_form() /p; /^units() /p; /^missing_fix_text() /,/^}/p" "$1")"; '
		. 'find "$3" -type f -print0 | xargs -0 grep -hIs "" | sed "s/^/ /" | normal_form | units > "$2/units"; missing_fix_text "$2" "$2/units" "$4"';
	return trim((string)shell_exec(implode(' ', array_map('escapeshellarg', array('bash', '-c', $ask, 'ask', $install . '/install_package_fixes.sh', $scratch . '/server', $in, implode(',', $cves))))));
};
$on_next = function (string $dir, callable $provider, array $more = array()) use ($opts, $next, $no_person, $fixes, $prints, $tree) {
	return $opts($more + array('auto_dir' => $dir, 'fixes_dir' => $no_person, 'ubuntu_version' => $next, 'provider' => $provider,
		'fingerprints' => function (string $version) use ($dir, $fixes, $prints, $tree) {
			foreach (array($dir . '/php8.5', $fixes . '/php8.5') as $d) {
				if (PackageFixRecipeWriter::versionIn($d) === $version) { return $prints($d, $tree); }
			}
			return array();
		}));
};
$recipe_in = function (string $dir) { return (string)@file_get_contents($dir . '/php8.5/RECIPE'); };

$dir = $standing('fits', array('CVE-2026-1005', 'CVE-2026-1006'));
$asked = array();
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $ubuntu_next('fits', array(), 'Something else')));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-1005', 'CVE-2026-1006', 'CVE-2026-1007') && $asked === array('CVE-2026-1007 8.5.4 8.5.14'),
	'Ubuntu put out a build for something else: our patches still fit it, so both go on beside the new fix, and neither is looked for again', json_encode(array($r, $asked)));

// Ubuntu's new build has 1005 itself, and moved nothing of 1006.
$has = $ubuntu_next('has', array('src/a.c' => $patched($long['CVE-2026-1005'])), 'SECURITY UPDATE: overread - CVE-2026-1005');
$dir = $standing('has', array('CVE-2026-1005', 'CVE-2026-1006'));
$asked = array();
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $has));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-1006', 'CVE-2026-1007') && array_keys($r['in_ubuntu']) === array('CVE-2026-1005')
	&& strpos($r['in_ubuntu']['CVE-2026-1005'], 'its changelog names it') !== false && $r['lost'] === array() && $asked === array('CVE-2026-1007 8.5.4 8.5.14'),
	'a hole Ubuntu\'s own new build closes leaves the recipe, by its changelog and its source', json_encode(array($r, $asked)));
check(strpos($recipe_in($dir), 'cves=CVE-2026-1006 CVE-2026-1007') !== false, 'the recipe names what is left', $recipe_in($dir));
$combined = $ubuntu_next('combined', array('src/a.c' => $patched($long['CVE-2026-1006'])), 'SECURITY UPDATE: two - CVE-2026-1004_1006');
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($standing('combined', array('CVE-2026-1006')), $combined));
check(array_keys($r['in_ubuntu']) === array('CVE-2026-1006'), 'also when the changelog names several by one number', json_encode($r));

// The changelog names it, and the code is not there: a claim, not the fix.
$claims = $ubuntu_next('claims', array('src/a.c' => str_replace('line3', 'line3 moved', $a_c)), 'SECURITY UPDATE: overread - CVE-2026-1005');
$dir = $standing('claims', array('CVE-2026-1005', 'CVE-2026-1006'));
$before = $recipe_in($dir);
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $claims));
check($r['status'] === 'would_lose' && array_keys($r['lost']) === array('CVE-2026-1005') && $r['in_ubuntu'] === array() && $recipe_in($dir) === $before,
	'a changelog that names it over a source without the code is not enough: nothing is written, and the recipe that stands is as it was', json_encode($r));
// And the code without the name is the finder's to judge.
$silent = $ubuntu_next('silent', array('src/a.c' => $patched($long['CVE-2026-1005'])), 'Something else');
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($standing('silent', array('CVE-2026-1005')), $silent));
check($r['status'] === 'would_lose' && $r['in_ubuntu'] === array(), 'nor is the code without the name', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b, array('fingerprints' => null) + $on_next($standing('unrecorded', array('CVE-2026-1005')), $has));
check($r['status'] === 'would_lose' && $r['in_ubuntu'] === array(), 'nor is a build whose record of its patches\' code cannot be read', json_encode($r));

// The code is told as the servers tell it: by what our build recorded of each patch.
$shape = function (string $name, array $old, array $new, array $ubuntu, array $nameless = array(), string $unrecorded = '') use ($scratch, $tree, $standing, $ubuntu_next, $diff, $prints, $on_next, $server_misses, $b) {
	// The base our patches were made for, and Ubuntu's next build, whose changelog names the hole.
	$from = $scratch . '/from_' . $name;
	exec('cp -a ' . escapeshellarg($tree) . ' ' . escapeshellarg($from));
	$patches = array();
	foreach ($old as $rel => $text) {
		file_put_contents($from . '/' . $rel, $text);
		$file = in_array($rel, $nameless, true) ? '0001-helper.patch' : '0002-CVE-2026-1005.patch';
		$patches[$file] = 'Origin: https://github.com/php/php-src/commit/' . hash('sha1', $rel) . "\n\n" . $diff($rel, $text, $new[$rel]);
	}
	$dir = $standing($name, array(), $patches, array('CVE-2026-1005'));
	$provider = $ubuntu_next($name, $ubuntu, 'SECURITY UPDATE: overread - CVE-2026-1005');
	$recorded = array_values(array_filter($prints($dir . '/php8.5', $from), function ($p) use ($unrecorded) { return $p[0] !== $unrecorded; }));
	$r = PackageFixRecipeWriter::write('php8.5', $b, array('fingerprints' => function () use ($recorded) { return $recorded; }) + $on_next($dir, $provider));
	return array(isset($r['in_ubuntu']['CVE-2026-1005']), $server_misses($recorded, $provider()['tree'], array('CVE-2026-1005')) === '', $r);
};
$late = "int f(char *b, int n) {\n\tint used = prepare_the_buffer(b, n);\n\tcopy_into_the_buffer(b, n);\n\tif (n > LENGTH_OF_THE_BUFFER) return -1;\n\tint c = 0;\n\treturn used + c;\n}\n";
$early = "int f(char *b, int n) {\n\tif (n > LENGTH_OF_THE_BUFFER) return -1;\n\tint used = prepare_the_buffer(b, n);\n\tcopy_into_the_buffer(b, n);\n\tint c = 0;\n\treturn used + c;\n}\n";
$near = function (string $text) { return str_replace('int c = 0;', 'int c = 1;', $text); };
list($ours, $theirs, $r) = $shape('moves', array('src/f.c' => $late), array('src/f.c' => $early), array('src/f.c' => $near($late)));
check(!$ours && !$theirs && $r['status'] === 'would_lose', 'a patch that moves a check: the line it adds is in the code that still has the hole, and proves nothing', json_encode($r));
$moved_there = "long f(char *b, int n) {\n\tif (n > LENGTH_OF_THE_BUFFER) return -1;\n\tint used = prepare_the_buffer(b, n);\n\tcopy_into_the_buffer(b, n);\n\tint c = 1;\n\treturn used + c;\n}\n";
list($ours, $theirs, $r) = $shape('moves2', array('src/f.c' => "int f(char *b, int n) {\n" . substr($late, strpos($late, "\tint used"))), array('src/f.c' => $early),
	array('src/f.c' => str_replace('long f(char *b, int n) {', "int f(char *b, int n) {", $moved_there)));
check($ours && $theirs, 'the move made there: closed', json_encode($r));
$one = array("a\nb\nc\n", "a\nb the first part of the fix, its helper\nc\n");
$two = array("a\nb\nc\n", "a\nb the second part of the fix, its caller\nc\n");
list($ours, $theirs, $r) = $shape('parts', array('src/one.c' => $one[0], 'src/two.c' => $two[0]), array('src/one.c' => $one[1], 'src/two.c' => $two[1]),
	array('src/one.c' => "a\nb\nc moved\n", 'src/two.c' => $two[1]), array('src/one.c'));
check(!$ours && !$theirs && $r['status'] === 'would_lose', 'a patch that names no hole counts for each of them: Ubuntu has the other part only', json_encode($r));
list($ours, $theirs, $r) = $shape('parts2', array('src/one.c' => $one[0], 'src/two.c' => $two[0]), array('src/one.c' => $one[1], 'src/two.c' => $two[1]),
	array('src/one.c' => $one[1], 'src/two.c' => $two[1]), array('src/one.c'));
check($ours && $theirs, 'Ubuntu has both: closed', json_encode($r));
list($ours, , $r) = $shape('parts3', array('src/one.c' => $one[0], 'src/two.c' => $two[0]), array('src/one.c' => $one[1], 'src/two.c' => $two[1]),
	array('src/one.c' => "a\nb\nc moved\n", 'src/two.c' => $two[1]), array('src/one.c'), '0001-helper.patch');
check(!$ours, 'a patch the record says nothing of counts as missing', json_encode($r));
list($ours, $theirs, $r) = $shape('short', array('src/s.c' => "start(x);\ny = 1;\nend(x);\n"), array('src/s.c' => "start(x);\nif (!x)\n  return;\ny = 1;\nend(x);\n"),
	array('src/s.c' => "start(x);\nif (!x)\n\treturn;\ny = 1;\nend(x);\n"));
check($ours && $theirs, 'a fix of short lines is told by three in a row, whatever their white space', json_encode($r));

// Ubuntu changed the lines beside it: our patch no longer fits.
$moved = $ubuntu_next('moved', array('src/a.c' => str_replace('line3', 'line3 moved', $a_c)), 'Something else');
$dir = $standing('moved', array('CVE-2026-1005', 'CVE-2026-1006'));
$asked = array(); $asked_commits = array();
$advised = array('drivers' => array('PHP' => array('error' => '', 'read_at' => 1, 'advisories' => array('CVE-2026-1005' => array('fixed_in' => '8.5.12, 8.4.19', 'ids' => array('GHSA-x'), 'commits' => array($c1))))));
$ids_seen = null;
$found_again = function ($source, $cve, $ctx) use ($finder, $commit, $diff, $a_c, &$ids_seen) {
	if ($cve !== 'CVE-2026-1005') { return $finder($source, $cve, $ctx); }
	$finder($source, $cve, $ctx);
	$ids_seen = $ctx['ids'];
	$old = str_replace('line3', 'line3 moved', $a_c);
	return array('commits' => array($commit(str_repeat('5', 40), 'Fix five', $diff('src/a.c', $old, str_replace('line2', 'line2 checks its length first', $old)))), 'reason' => '', 'fixed_version' => '8.5.12');
};
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $moved, array('finder' => $found_again, 'watch_state' => $advised)));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-1006', 'CVE-2026-1005', 'CVE-2026-1007') && $r['lost'] === array(),
	'a patch that no longer fits is looked for again, and the one found goes on', json_encode($r));
check(in_array('CVE-2026-1005 8.5.4 8.5.12, 8.4.19', $asked, true) && $ids_seen === array('GHSA-x') && $asked_commits['CVE-2026-1005'] === array($c1),
	'with the release, the project\'s number and the commits the watch stored of it', json_encode(array($asked, $ids_seen, $asked_commits)));

$dir = $standing('lost', array('CVE-2026-1005', 'CVE-2026-1006'));
$before = $recipe_in($dir);
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $moved, array('watch_state' => $advised)));
check($r['status'] === 'would_lose' && $r['lost'] === array('CVE-2026-1005' => 'no upstream commit names CVE-2026-1005')
	&& $r['carried'] === array('CVE-2026-1006', 'CVE-2026-1007') && strpos($r['reason'], 'CVE-2026-1005') !== false,
	'found nowhere: the writer stops, names it, and says what the new build would close', json_encode($r));
check($recipe_in($dir) === $before && !glob($dir . '/.work-*'), 'nothing is written', $recipe_in($dir));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $moved, array('without' => array('CVE-2026-9999'))));
check($r['status'] === 'would_lose', 'a yes to another hole is no yes to this one', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $moved, array('without' => array('CVE-2026-1005'))));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-1006', 'CVE-2026-1007') && array_keys($r['lost']) === array('CVE-2026-1005')
	&& strpos($recipe_in($dir), '# Without CVE-2026-1005') !== false && strpos($recipe_in($dir), "\ncves=CVE-2026-1006 CVE-2026-1007\n") !== false,
	'a person said to go on without it: written, naming only what it closes, and saying so', $recipe_in($dir));
$out = $build_checks($dir . '/php8.5');
check(strpos($out, "no php8.5_{$next}.dsc was fetched") !== false, 'build.sh accepts that recipe', $out);
$r = PackageFixRecipeWriter::write('php8.5', $b + array('CVE-2026-1001' => array('fixed_in' => '8.5.13')), $on_next($dir, $ubuntu_next('later', array(), 'x'), array('held' => array('CVE-2026-1006', 'CVE-2026-1007'))));
check($r['status'] === 'written' && $r['lost'] === array(), 'the next one is held to what the build on offer closes by then', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($scratch . '/auto_gone', $ubuntu_next('gone', array(), 'x'), array('held' => array('CVE-2026-1005'))));
check($r['status'] === 'would_lose' && array_keys($r['lost']) === array('CVE-2026-1005') && !is_dir($scratch . '/auto_gone/php8.5'),
	'a hole the build on offer closes and no recipe here knows of counts the same', json_encode($r));

// A person's own recipe, on the base before this one, and no automatic one.
$dir = $scratch . '/auto_person';
$r = PackageFixRecipeWriter::write('php8.5', $b, array('fixes_dir' => $fixes) + $on_next($dir, $ubuntu_next('person', array(), 'Something else')));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-129291', 'CVE-2026-1007'), 'a person\'s patch goes on to the new base too', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b, array('fixes_dir' => $fixes) + $on_next($scratch . '/auto_person2', $ubuntu_next('person2', array('src/a.c' => str_replace('line6', 'line6 moved', $a_c)), 'x')));
check($r['status'] === 'would_lose' && array_keys($r['lost']) === array('CVE-2026-129291'), 'and is not dropped where it no longer fits', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b, array('fixes_dir' => $fixes, 'withdrawn' => array($base . '+joinery1')) + $on_next($scratch . '/auto_person3', $ubuntu_next('person3', array(), 'x')));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-1007'), 'one whose build was withdrawn holds nothing', json_encode($r));
// An automatic one beside it that names the very same commit, for another hole.
$dir = $standing('same_commit', array(), array('0001-CVE-2026-1006.patch' => (string)file_get_contents($fixes . '/php8.5/patches/0001-CVE-2026-129291.patch')), array('CVE-2026-1006'));
$r = PackageFixRecipeWriter::write('php8.5', $b, array('fixes_dir' => $fixes, 'held' => array('CVE-2026-129291', 'CVE-2026-1006')) + $on_next($dir, $ubuntu_next('same_commit', array(), 'x')));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-129291', 'CVE-2026-1006', 'CVE-2026-1007'), 'a commit two recipes have is taken once, for the holes of both', json_encode($r));

// A yes is for the new holes it was given for, and for no others.
$m = array('CVE-2026-1009' => array('fixed_in' => ''));
$yes = array('without' => array('CVE-2026-1005'), 'for' => array('CVE-2026-1009'));
$dir = $standing('for', array('CVE-2026-1005', 'CVE-2026-1006'));
$r = PackageFixRecipeWriter::write('php8.5', $b + $m, $on_next($dir, $moved, $yes));
check($r['status'] === 'would_lose' && array_keys($r['lost']) === array('CVE-2026-1005') && $r['carried'] === array('CVE-2026-1006', 'CVE-2026-1007') && isset($r['failed']['CVE-2026-1009']),
	'a hole given up for a fix that cannot be found is not opened for another one', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b + $m, $on_next($dir, $moved, array('for' => array('CVE-2026-1007')) + $yes));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-1006', 'CVE-2026-1007'), 'given up for the one that is there: written', json_encode($r));

// Once it left, it is not looked for again while Ubuntu's tracker still shows it open.
$dir = $standing('settled', array('CVE-2026-1005', 'CVE-2026-1006'));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $has));
check($r['settled'] === array('CVE-2026-1005' => array('on' => $next, 'code' => array('line2 checks its length first'))), 'a hole that leaves is named with the Ubuntu build that has it, and the code seen there', json_encode($r));
$asked = array();
$again = array('CVE-2026-1005' => array('fixed_in' => '8.5.12'));
$r2 = PackageFixRecipeWriter::write('php8.5', $again, $on_next($dir, $has, array('settled' => $r['settled'])));
check($r2['status'] === 'in_ubuntu' && array_keys($r2['in_ubuntu']) === array('CVE-2026-1005') && $asked === array() && $r2['settled'] === $r['settled'], 'asked for again on that build: nothing is looked for, built or owed', json_encode(array($r2, $asked)));
// A newer build of Ubuntu's: its source is asked again, for it may have taken the fix out.
$newer = array('settled' => $r['settled'], 'ubuntu_version' => '8.5.4-0ubuntu1.8');
$r2 = PackageFixRecipeWriter::write('php8.5', $again, $newer + $on_next($scratch . '/auto_still', $has));
check($r2['status'] === 'in_ubuntu' && $r2['settled']['CVE-2026-1005']['on'] === '8.5.4-0ubuntu1.8' && $asked === array(), 'a newer build that has the code still: the same, from that build on', json_encode($r2));
$five = function ($source, $cve, $ctx) use ($finder, $commit, $diff, $a_c, $patched, $long) {
	return $cve !== 'CVE-2026-1005' ? $finder($source, $cve, $ctx)
		: array('commits' => array($commit(str_repeat('5', 40), 'Fix five', $diff('src/a.c', $a_c, $patched($long['CVE-2026-1005'])))), 'reason' => '', 'fixed_version' => '8.5.12');
};
$r2 = PackageFixRecipeWriter::write('php8.5', $again, $newer + $on_next($scratch . '/auto_reverted', $ubuntu_next('reverted', array(), 'REGRESSION UPDATE'), array('finder' => $five)));
check($r2['status'] === 'written' && $r2['carried'] === array('CVE-2026-1005') && $r2['settled'] === array(), 'one that took the fix out again: looked for like any other, and ours has it', json_encode($r2));
$by_release = array('settled' => array('CVE-2026-1005' => array('on' => $next, 'release' => '8.5.5')));
foreach (array('8.5.6-0ubuntu1.1' => 'in_ubuntu', '8.6.1-0ubuntu1.1' => 'failed') as $v => $want_status) {
	$r2 = PackageFixRecipeWriter::write('php8.5', $again, $by_release + array('ubuntu_version' => $v) + $on_next($scratch . '/auto_by_release', $ubuntu_next('by_release_' . $want_status, array(), 'x'),
		array('finder' => function () { return array('commits' => array(), 'reason' => 'none', 'fixed_version' => ''); })));
	check(($r2['status'] === 'in_ubuntu') === ($want_status === 'in_ubuntu'), 'one settled by upstream\'s release, on ' . $v . ': ' . $want_status, json_encode($r2));
}
$r2 = PackageFixRecipeWriter::write('php8.5', $again, $on_next($dir, $has, array('settled' => array('CVE-2026-1005' => array('on' => '8.5.4-0ubuntu1.8') + $r['settled']['CVE-2026-1005']))));
check($r2['in_ubuntu'] === array() && $asked !== array(), 'seen on a newer build than the one Ubuntu has now: looked for', json_encode($r2));
$r2 = PackageFixRecipeWriter::write('php8.5', $again, $on_next($standing('settled2', array('CVE-2026-1005')), $moved, array('settled' => $r['settled'])));
check($r2['status'] !== 'in_ubuntu' && $r2['in_ubuntu'] === array(), 'nor for one the build on offer closes: that is proved each time', json_encode($r2));

// A commit in the release Ubuntu stands on that names the hole: enough for a new one, not for one our build closes on that release.
$git = $scratch . '/history';
mkdir($git, 0700);
$g = function (string $args) use ($git) { exec('cd ' . escapeshellarg($git) . ' && GIT_CONFIG_GLOBAL=/dev/null git -c user.name=x -c user.email=x@example.test ' . $args . ' 2>&1', $o, $code); if ($code !== 0) { throw new Exception(implode(' ', $o)); } return implode("\n", $o); };
$g('init -q -b main .');
file_put_contents($git . '/a.c', "1\n"); $g('add a.c'); $g("commit -q -m 'First try at CVE-2026-1005'"); $g('tag php-8.5.4');
file_put_contents($git . '/a.c', "2\n"); $g("commit -q -am 'Another thing'"); $g('tag php-8.5.5');
$real = function ($source, $cve, $ctx) use ($git, $finder) {
	return $cve === 'CVE-2026-1007' ? $finder($source, $cve, $ctx) : UpstreamFixFinder::find($source, $cve, array('git_dir' => $git . '/.git', 'tag_verifier' => function () { return ''; }) + $ctx);
};
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($standing('first_try', array('CVE-2026-1005')), $moved, array('finder' => $real)));
check($r['status'] === 'would_lose' && $r['in_ubuntu'] === array() && strpos($r['lost']['CVE-2026-1005'], 'does not hold the code of our patch') !== false, 'a first try at it, named in that release, does not take it out of our build', json_encode($r));
$forged = array('drivers' => array('PHP' => array('error' => '', 'read_at' => 1, 'advisories' => array('CVE-2026-1006' => array('commits' => array($g('rev-list --max-parents=0 main')))))));
$beside_6 = $ubuntu_next('beside_6', array('src/a.c' => str_replace('line8', 'line8 moved', $a_c)), 'Something else');
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($standing('forged', array('CVE-2026-1006')), $beside_6, array('finder' => $real, 'watch_state' => $forged)));
check($r['status'] === 'would_lose' && $r['in_ubuntu'] === array(), 'nor does an old commit the watch\'s setting names as its fix', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($standing('both_say', array('CVE-2026-1005')), $silent, array('finder' => $real)));
check($r['status'] === 'written' && $r['settled'] === array('CVE-2026-1005' => array('on' => $next, 'code' => array('line2 checks its length first'))), 'with our patch\'s code in Ubuntu\'s source it does, though the changelog names nothing', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1005' => array('fixed_in' => '')), $on_next($scratch . '/auto_new_in_base', $moved, array('finder' => $real)));
check($r['status'] === 'in_ubuntu' && $r['settled'] === array(), 'one no build of ours closes: in Ubuntu\'s build, as the finder says', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1005' => array('fixed_in' => '')), array('ubuntu_version' => '8.5.4-0ubuntu1.8')
	+ $on_next($scratch . '/auto_closed_once', $moved, array('finder' => $real, 'settled' => array('CVE-2026-1005' => array('on' => $next, 'code' => array('line2 checks its length first')))))); 
check($r['status'] === 'failed' && $r['in_ubuntu'] === array(), 'nor is it enough for one a build of ours closed once', json_encode($r));

// An earlier recipe on upstream's own release: the release closes what no patch of its own does.
$on_release = function (string $name, string $at, array $cves, array $patches) use ($scratch, $sha, $fixes) {
	$dir = $scratch . '/' . $name;
	mkdir($dir . '/php8.5/patches', 0700, true);
	file_put_contents($dir . '/php8.5/RECIPE', "state=active\nubuntu_source=php8.5 {$at}\ndsc_sha256={$sha}\nrevision=1\ncves=" . implode(' ', $cves) . "\nchangelog_from=php8.5-common\ndate=2026-11-20\ntest=default\n"
		. "upstream_release=8.5.5 https://www.php.net/d/php-8.5.5.tar.xz https://www.php.net/d/php-8.5.5.tar.xz.asc\n");
	foreach ($patches as $file => $text) { file_put_contents($dir . '/php8.5/patches/' . $file, $text); }
	copy($fixes . '/UPSTREAMS', $dir . '/UPSTREAMS');
	return $dir;
};
$p6 = array('0001-CVE-2026-1006.patch' => 'Origin: https://github.com/php/php-src/commit/' . str_repeat('6', 40) . "\n\n" . $diff('src/a.c', $a_c, $patched($long['CVE-2026-1006'])));
$plain = $ubuntu_next('plain', array(), 'x');
foreach (array('same base' => $next, 'another base' => $base) as $what => $at) {
	$dir = $on_release('release_' . strtr($what, ' ', '_'), $at, array('CVE-2026-1005', 'CVE-2026-1006'), $p6);
	$r = PackageFixRecipeWriter::write('php8.5', $b, array('fixes_dir' => $dir) + $on_next($dir . '_auto', $plain));
	check($r['status'] === 'would_lose' && array_keys($r['lost']) === array('CVE-2026-1005') && $r['carried'] === array('CVE-2026-1006', 'CVE-2026-1007'),
		'on ' . $what . ': its own patch goes on and closes its own hole, not the one the release closed', json_encode($r));
}
$dir = $scratch . '/release_same_base';
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1005' => array('fixed_in' => '8.5.5')), array('fixes_dir' => $dir) + $on_next($dir . '_auto2', $plain));
check($r['status'] === 'unchanged' && $r['carried'] === array('CVE-2026-1005', 'CVE-2026-1006') && !is_dir($dir . '_auto2/php8.5'), 'one that closes all that is asked for stands as it is', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b, array('fixes_dir' => $dir, 'ubuntu_version' => '8.5.6-0ubuntu1.1') + $on_next($dir . '_auto3', $plain));
check($r['status'] === 'written' && $r['settled'] === array('CVE-2026-1005' => array('on' => '8.5.6-0ubuntu1.1', 'release' => '8.5.5')) && $r['carried'] === array('CVE-2026-1006', 'CVE-2026-1007'),
	'once Ubuntu\'s build stands on a later release of that line, it has what that release closed', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b, array('fixes_dir' => $dir, 'ubuntu_version' => '8.6.1-0ubuntu1.1') + $on_next($dir . '_auto4', $plain));
check($r['status'] === 'would_lose', 'another line says nothing of it', json_encode($r));

// A hole that rides on another's patch, and a patch that names no hole.
$dir = $standing('rides', array('CVE-2026-1005', 'CVE-2026-1006'), array(), array('CVE-2026-1008'));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $has));
check($r['status'] === 'would_lose' && array_keys($r['lost']) === array('CVE-2026-1008'), 'a hole with no patch of its own is not taken as closed once its recipe no longer goes on whole', json_encode($r));
// One upstream commit closes two, its patch named for the first; Ubuntu's changelog names the second and the code is not there.
$two_in_one = $ubuntu_next('two_in_one', array('src/a.c' => str_replace('line3', 'line3 moved', $a_c)), 'SECURITY UPDATE: x - CVE-2026-1008');
$dir = $standing('two_in_one', array('CVE-2026-1005'), array(), array('CVE-2026-1008'));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $two_in_one));
check($r['status'] === 'would_lose' && array_keys($r['lost']) === array('CVE-2026-1005', 'CVE-2026-1008') && $r['in_ubuntu'] === array(), 'nor is it in Ubuntu\'s build by its name alone: the question names both', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $two_in_one, array('without' => array('CVE-2026-1005'), 'for' => array('CVE-2026-1007'))));
check($r['status'] === 'would_lose', 'and a yes to the first opens no second', json_encode($r));
$dir = $standing('two_in_one2', array('CVE-2026-1005'), array(), array('CVE-2026-1008'));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $ubuntu_next('two_in_one2', array('src/a.c' => $patched($long['CVE-2026-1005'])), 'SECURITY UPDATE: x - CVE-2026-1005_1008')));
check($r['status'] === 'written' && array_keys($r['in_ubuntu']) === array('CVE-2026-1005', 'CVE-2026-1008'), 'with the code there, both are', json_encode($r));
// One patch named for two holes, beside one that no longer fits because Ubuntu has it.
$dir = $standing('named_both', array('CVE-2026-1005'), array('0002-CVE-2026-1006-CVE-2026-1008.patch' => 'Origin: https://github.com/php/php-src/commit/' . str_repeat('8', 40) . "\n\n" . $diff('src/a.c', $a_c, $patched($long['CVE-2026-1006']))), array('CVE-2026-1006', 'CVE-2026-1008'));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $has));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-1006', 'CVE-2026-1008', 'CVE-2026-1007') && array_keys($r['in_ubuntu']) === array('CVE-2026-1005'), 'a patch named for two goes on for both', json_encode($r));
$dir = $standing('loose', array('CVE-2026-1006'), array('0000-first.patch' => "Origin: https://github.com/php/php-src/commit/" . str_repeat('9', 40) . "\n\n" . $diff('src/a.c', $a_c, $patched(array(3 => 'line3 by hand'))) ));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $ubuntu_next('loose', array('src/a.c' => str_replace('line1', 'line1 moved', $a_c)), 'x')));
check($r['status'] === 'would_lose' && array_keys($r['lost']) === array('CVE-2026-1006'), 'a patch is not taken alone when one it may stand on no longer fits', json_encode($r));

// What was asked for is in Ubuntu's new build; ours is made again on it, or left alone.
$in_next = function ($source, $cve, $ctx) use ($finder) {
	return $cve === 'CVE-2026-1007' ? array('commits' => array(), 'reason' => 'already carries it (abc Fix)', 'fixed_version' => '', 'in_base' => '8.5.4') : $finder($source, $cve, $ctx);
};
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($standing('asked_in', array('CVE-2026-1006')), $ubuntu_next('asked_in', array(), 'x'), array('finder' => $in_next)));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-1006') && $r['fallback'] === null, 'Ubuntu\'s new build has the new fix, ours the earlier one: ours is made again on it, so servers have both', json_encode($r));
$dir = $standing('asked_in2', array('CVE-2026-1005', 'CVE-2026-1006'));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $moved, array('finder' => $in_next)));
check($r['status'] === 'in_ubuntu' && strpos($recipe_in($dir), 'revision=4') !== false, 'not when that would open an earlier one: nothing is written', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', $b, $on_next($dir, $moved, array('finder' => $in_next, 'without' => array('CVE-2026-1005'), 'for' => array('CVE-2026-1007'))));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-1006') && array_keys($r['lost']) === array('CVE-2026-1005'), 'unless a person gave that one up for it: a build on Ubuntu\'s new one closes what it was given up for', json_encode($r));
unset($found['CVE-2026-1007']);

section('Nothing applies: upstream\'s release, or a person');

$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1002' => array('fixed_in' => '8.5.13')), $opts(array('auto_dir' => $scratch . '/auto2')));
check($r['status'] === 'would_lose' && array_keys($r['lost']) === array('CVE-2026-129291') && strpos($r['lost']['CVE-2026-129291'], 'no release is known that fixes it') !== false
	&& !is_dir($scratch . '/auto2/php8.5'),
	'a person\'s patch whose hole no known release closes: upstream\'s release would throw it away, so nothing is written', json_encode($r));
$fixed_by = function (string $release) { return array('drivers' => array('PHP' => array('error' => '', 'read_at' => 1, 'advisories' => array('CVE-2026-129291' => array('fixed_in' => $release))))); };
$later = $fixed_by('8.5.15, 8.4.22');
$tagged = function ($source, $cve, $ctx) use ($finder) {
	return $cve === 'CVE-2026-129291' ? array('commits' => array(), 'reason' => 'no upstream commit names it', 'fixed_version' => strtok($ctx['fixed_in'], ',')) : $finder($source, $cve, $ctx);
};
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1002' => array('fixed_in' => '8.5.13')), $opts(array('auto_dir' => $scratch . '/auto2high', 'watch_state' => $later, 'finder' => $tagged)));
check($r['status'] === 'written' && strpos((string)file_get_contents($scratch . '/auto2high/php8.5/RECIPE'), "\nupstream_release=8.5.15 ") !== false,
	'the release is the highest over every hole the recipe names, not only the new ones', json_encode($r));
$not_out = function ($source, $cve, $ctx) use ($finder) {
	return $cve === 'CVE-2026-129291' ? array('commits' => array(), 'reason' => 'no tag php-8.5.15', 'fixed_version' => '', 'unreleased' => '8.5.15') : $finder($source, $cve, $ctx);
};
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1002' => array('fixed_in' => '8.5.13')), $opts(array('auto_dir' => $scratch . '/auto2wait', 'watch_state' => $later, 'finder' => $not_out)));
check($r['status'] === 'would_lose' && array_keys($r['lost']) === array('CVE-2026-129291'), 'a release that is not out yet closes nothing', json_encode($r));
$guess = function ($source, $cve, $ctx) use ($finder) {
	return $cve === 'CVE-2026-129291' ? array('commits' => array(), 'reason' => 'no upstream commit names it', 'fixed_version' => '8.5.16') : $finder($source, $cve, $ctx);
};
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1002' => array('fixed_in' => '8.5.13')), $opts(array('auto_dir' => $scratch . '/auto2guess', 'finder' => $guess)));
check($r['status'] === 'would_lose', 'nor does the line\'s newest release, when nothing says it has the fix', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1009' => array('fixed_in' => '')), $opts(array('auto_dir' => $scratch . '/auto2unknown', 'fixes_dir' => $no_person,
	'finder' => function () { return array('commits' => array(), 'reason' => 'no upstream commit names it', 'fixed_version' => '8.5.16'); })));
check($r['status'] === 'failed' && strpos($r['reason'], 'the release that fixes it is not known') !== false, 'nor is one asked for closed by it', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1002' => array('fixed_in' => '8.5.13')), $opts(array('auto_dir' => $scratch . '/auto2without', 'without' => array('CVE-2026-129291'))));
check($r['status'] === 'written' && $r['carried'] === array('CVE-2026-1002') && strpos((string)file_get_contents($scratch . '/auto2without/php8.5/RECIPE'), "\ncves=CVE-2026-1002\n") !== false,
	'a person said to go on without it: the recipe names only what the release closes', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1002' => array('fixed_in' => '8.5.13')), $opts(array('auto_dir' => $scratch . '/auto2', 'watch_state' => $fixed_by('8.5.12'), 'finder' => $tagged)));
check($r['status'] === 'written' && $r['fallback'] === 'upstream_release', 'every CVE asked for failed: the recipe rebuilds on upstream\'s release', json_encode($r));
$rec = (string)@file_get_contents($scratch . '/auto2/php8.5/RECIPE');
check(preg_match('~^upstream_release=8\.5\.13 https://www\.php\.net/distributions/php-8\.5\.13\.tar\.xz https://www\.php\.net/distributions/php-8\.5\.13\.tar\.xz\.asc$~m', $rec) === 1,
	'upstream_release=<version> <tarball> <signature>', $rec);
check(preg_match('/^cves=CVE-2026-129291 CVE-2026-1002$/m', $rec) === 1 && !glob($scratch . '/auto2/php8.5/patches/*.patch'), 'carrying every CVE, with no patches', $rec);
check(isset($r['failed']['CVE-2026-1002']), 'why the patch failed is still said');
$r = PackageFixRecipeWriter::write('postgresql-18', array('CVE-2026-2001' => array('fixed_in' => '18.2')), $opts(array('ubuntu_version' => '18.1-1')));
check($r['status'] === 'failed' && !is_dir($auto . '/postgresql-18') && strpos($r['reason'], 'publishes no signed release') !== false, 'no signed release: failed, nothing written', json_encode($r));
check(strpos($r['failed']['CVE-2026-2001'] ?? '', 'no upstream commit') !== false, 'with the finder\'s reason per CVE');
$unreleased = function ($source, $cve, $ctx) {
	return array('commits' => array(), 'reason' => "php8.5's upstream has no tag php-8.5.14 for the fixed release 8.5.14", 'fixed_version' => '', 'unreleased' => '8.5.14');
};
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1009' => array('fixed_in' => '8.5.14')), $opts(array('auto_dir' => $scratch . '/auto_wait1', 'finder' => $unreleased)));
check($r['status'] === 'waiting' && $r['waiting'] === array('CVE-2026-1009' => '8.5.14') && !is_dir($scratch . '/auto_wait1/php8.5')
	&& strpos($r['reason'], 'in 8.5.14, which it has not released yet') !== false,
	'a fix in a release upstream has not tagged: waiting for it, nothing written, no rebuild on a release that is not out', json_encode($r));
$mixed = function ($source, $cve, $ctx) use ($finder, $unreleased) { return $cve === 'CVE-2026-1009' ? $unreleased($source, $cve, $ctx) : $finder($source, $cve, $ctx); };
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1001' => array('fixed_in' => '8.5.13'), 'CVE-2026-1009' => array('fixed_in' => '8.5.14')),
	$opts(array('auto_dir' => $scratch . '/auto_wait2', 'finder' => $mixed)));
check($r['status'] === 'written' && $r['fallback'] === null && in_array('CVE-2026-1001', $r['carried'], true) && ($r['waiting']['CVE-2026-1009'] ?? '') === '8.5.14',
	'beside one that applies: the recipe carries it, and the other is said to wait', json_encode($r));

section('Already in the release Ubuntu\'s build is on');

$in_base = function ($source, $cve, $ctx) {
	return array('commits' => array(), 'reason' => "upstream's {$ctx['base_upstream']}, the release Ubuntu's build is on, already carries it (abcdef123456 Fix)",
		'fixed_version' => '', 'unreleased' => '', 'in_base' => $ctx['base_upstream']);
};
$r = PackageFixRecipeWriter::write('postgresql-18', array('CVE-2026-2002' => array('fixed_in' => '')), $opts(array('ubuntu_version' => '18.1-1', 'finder' => $in_base)));
check($r['status'] === 'in_ubuntu' && !is_dir($auto . '/postgresql-18') && $r['failed'] === array(), 'every CVE asked for is in Ubuntu\'s build: in_ubuntu, nothing written, nothing failed', json_encode($r));
check(strpos($r['in_ubuntu']['CVE-2026-2002'] ?? '', 'already carries it (abcdef123456') !== false, 'with the finder\'s reason', json_encode($r['in_ubuntu']));
$part = function ($source, $cve, $ctx) use ($finder, $in_base) { return $cve === 'CVE-2026-1010' ? $in_base($source, $cve, $ctx) : $finder($source, $cve, $ctx); };
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1001' => array('fixed_in' => '8.5.13'), 'CVE-2026-1010' => array('fixed_in' => '')),
	$opts(array('auto_dir' => $scratch . '/auto_inub', 'finder' => $part)));
check($r['status'] === 'written' && in_array('CVE-2026-1001', $r['carried'], true) && !in_array('CVE-2026-1010', $r['carried'], true)
	&& isset($r['in_ubuntu']['CVE-2026-1010']) && !isset($r['failed']['CVE-2026-1010']),
	'beside one that applies: that one is carried, the other is in Ubuntu\'s build, not failed', json_encode($r));
check(strpos((string)@file_get_contents($scratch . '/auto_inub/php8.5/RECIPE'), 'CVE-2026-1010') === false, 'and the recipe does not name it');
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1010' => array('fixed_in' => '')), $opts(array('auto_dir' => $scratch . '/auto_inub2', 'finder' => $in_base)));
check($r['status'] === 'in_ubuntu' && !is_dir($scratch . '/auto_inub2/php8.5'), 'beside only a person\'s recipe: no automatic recipe is needed', json_encode($r));

section('Refusals');

$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1001' => array()), $opts(array('auto_dir' => $scratch . '/auto3', 'provider' => function () { return array('error' => 'apt could not fetch it'); })));
check($r['status'] === 'failed' && ($r['failed']['CVE-2026-1001'] ?? '') === 'apt could not fetch it' && !is_dir($scratch . '/auto_wait1/php8.5'), 'no Ubuntu source: failed, with apt\'s reason', json_encode($r));
$r = PackageFixRecipeWriter::write('php8.5', array('nope' => array()), $opts());
check($r['status'] === 'failed', 'a key that is not a CVE id is refused');
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1001' => array()), $opts(array('ubuntu_version' => 'x y')));
check($r['status'] === 'failed', 'a base that is not a package version is refused');
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-129291' => array()), $opts(array('auto_dir' => $scratch . '/auto4')));
check($r['status'] === 'unchanged' && $r['revision'] === 1 && !is_dir($scratch . '/auto4/php8.5'), 'a CVE the person\'s recipe already carries: nothing to write', json_encode($r));

section('A withdrawn build is no starting point');

$wd = $scratch . '/auto_withdrawn';
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1001' => array('fixed_in' => '8.5.13')),
	$opts(array('auto_dir' => $wd, 'withdrawn' => array($base . '+joinery1'), 'min_revision' => 1, 'withdrawn_revision' => 1)));
$names = array_map('basename', glob($wd . '/php8.5/patches/*.patch') ?: array());
check($r['status'] === 'written' && $r['revision'] === 2 && $r['carried'] === array('CVE-2026-1001') && $names === array('0001-CVE-2026-1001.patch'),
	'the person\'s build was withdrawn: the next recipe carries none of its patches, at the next number', json_encode(array($r, $names)));
check(strpos((string)file_get_contents($wd . '/php8.5/RECIPE'), 'test_skip=ext/mysqli/tests ext/pdo_mysql/tests') !== false, 'what it says about the tests is kept');
$r = PackageFixRecipeWriter::write('php8.5', array('CVE-2026-1001' => array('fixed_in' => '8.5.13')),
	$opts(array('auto_dir' => $scratch . '/auto_withdrawn2', 'withdrawn' => array('8.5.4-0ubuntu1.1+joinery1'))));
check($r['carried'] === array('CVE-2026-129291', 'CVE-2026-1001'), 'an older build of it was: the person\'s recipe is the start as ever', json_encode($r));
check(PackageFixRecipeWriter::versionIn($wd . '/php8.5') === $base . '+joinery2' && PackageFixRecipeWriter::versionIn($scratch . '/nowhere') === '', 'the version a recipe is built as');
mkdir($scratch . '/release', 0700);
file_put_contents($scratch . '/release/RECIPE', "state=active\nubuntu_source=bind9 1:9.20.18-1ubuntu2.1\nrevision=3\ncves=CVE-2026-1001\nupstream_release=9.20.19 https://example.invalid/a https://example.invalid/b\n");
check(PackageFixRecipeWriter::versionIn($scratch . '/release') === '1:9.20.19-1ubuntu2.1+joinery3', 'and one on upstream\'s release, as build.sh names it', PackageFixRecipeWriter::versionIn($scratch . '/release'));

section('Pieces');

check(PackageFixRecipeWriter::touched("--- a/x/y.c\n+++ b/x/y.c\n--- /dev/null\n+++ b/new.c\n--- a/../evil\n") === array('x/y.c', 'new.c'), 'the files a patch touches, never outside the tree');
PackageFixRecipeWriter::$newest_provider = function ($s) { return $s === 'php8.5' ? '8.5.4-0ubuntu1.7' : '8.5.4-0ubuntu1.6+joinery1'; };
check(PackageFixRecipeWriter::newestUbuntuVersion('php8.5') === '8.5.4-0ubuntu1.7', 'newestUbuntuVersion: the build root\'s answer');
$threw = false;
try { PackageFixRecipeWriter::newestUbuntuVersion('other'); } catch (RuntimeException $e) { $threw = true; }
check($threw, 'a +joinery build is never the newest Ubuntu version');
PackageFixRecipeWriter::$newest_provider = null;

harness_finish();
