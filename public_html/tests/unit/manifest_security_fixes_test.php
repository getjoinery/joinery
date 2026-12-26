<?php
/** @joinery-test
 * name: manifest_security_fixes
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/plugins/**plugin.json, public_html/theme/**theme.json, public_html/includes/ComponentBase.php]
 */
/**
 * A package's `security_fixes`: which of its versions fixed a security
 * problem (package_security_fixes.md).
 *
 * A local fork is told which fixes it lacks by comparing two lists: the one
 * its source publishes and the one in its own manifest. That is only right
 * while entries are never removed from a manifest, and nothing but this test
 * holds that: the publish checks no mark. So this suite reads every manifest
 * against the last release, as well as pinning the reader, the comparison and
 * the rules.
 *
 * Run: php tests/unit/manifest_security_fixes_test.php
 *
 * @version 1.1 - a manifest the last release held and that cannot be read from it fails, in place of reading as not held
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

// ---------------------------------------------------------------------------
section('The reader keeps the well-formed entries');
// ---------------------------------------------------------------------------

$fixes = ComponentBase::security_fixes_of(array('security_fixes' => array(
	'1.3.6' => 'A booking could be read without signing in',
	'1.3' => 'two numbers',
	'1.3.7' => '',
	'1.3.8' => "two\nlines",
	'1.3.9' => str_repeat('x', 201),
	'1.4.0' => array('not text'),
	'1.4.1' => str_repeat('é', 200),
	'v1.4.2' => 'a letter in the version',
	'1.4.3 ' => 'a space after the version',
	'1.4.4' => "bad \xff byte",
	'1.4.5' => '   ',
)));
check(array_keys($fixes) === array('1.3.6', '1.4.1'), 'only the well-formed entries are kept', json_encode(array_keys($fixes)));
check($fixes['1.3.6'] === 'A booking could be read without signing in', 'with the line as written');
check(ComponentBase::security_fixes_of(array()) === array(), 'a manifest with no key has none');
check(ComponentBase::security_fixes_of(array('security_fixes' => 'yes')) === array(), 'a key that is not a list has none');
check(ComponentBase::security_fixes_of(array('security_fixes' => array('one', 'two'))) === array(), 'a plain list has none: its keys are not versions');

$ordered = ComponentBase::security_fixes_of(array('security_fixes' => array('1.10.0' => 'c', '1.2.0' => 'a', '1.9.3' => 'b')));
check(array_keys($ordered) === array('1.2.0', '1.9.3', '1.10.0'), 'entries come back in version order', json_encode(array_keys($ordered)));

// The packages were renumbered once, downward. "The newest by number" would
// then drop the newest entry, so the reader drops nothing for being old or many.
$renumbered = ComponentBase::security_fixes_of(array('security_fixes' => array('1.3.4' => 'a', '1.3.6' => 'b', '0.8.7' => 'c')));
check(count($renumbered) === 3 && isset($renumbered['0.8.7']), 'an entry numbered below older ones stays', json_encode(array_keys($renumbered)));
$many = array();
for ($i = 0; $i < 1500; $i++) { $many['1.0.' . $i] = 'fix ' . $i; }
check(count(ComponentBase::security_fixes_of(array('security_fixes' => $many))) === 1500, 'and none is dropped for being one of many');

// ---------------------------------------------------------------------------
section('A copy lacks the fixes its own manifest does not list');
// ---------------------------------------------------------------------------

$source = array('0.8.7' => 'A booking could be read without signing in', '0.8.9' => 'A second hole');
check(ComponentBase::security_fixes_missing($source, array()) === $source, 'a copy that lists nothing lacks every fix');
check(ComponentBase::security_fixes_missing($source, array('0.8.7' => 'A booking could be read without signing in')) === array('0.8.9' => 'A second hole'),
	'a fix the copy lists is not missing');
check(ComponentBase::security_fixes_missing($source, array('0.8.7' => 'made by hand here', '0.8.9' => 'and this one')) === array(),
	'the version decides, not the line: an owner who made the fix by hand lists it in their own words');
check(ComponentBase::security_fixes_missing($source, array('0.8.7' => 'x', '0.8.9' => 'y', '0.7.1' => 'a fix of their own')) === array(),
	'an entry only the copy has changes nothing');
check(ComponentBase::security_fixes_missing(array(), array('0.8.7' => 'x')) === array(), 'a source that lists none: none missing');
// A fork that started from 1.3.5, before the renumbering, and a fix marked
// 0.8.7 after it: no number is compared, so the fix is missing.
check(ComponentBase::security_fixes_missing(array('0.8.7' => 'A booking could be read without signing in'), ComponentBase::security_fixes_of(array('version' => '1.3.5')))
	=== array('0.8.7' => 'A booking could be read without signing in'), 'a copy numbered above the fix still lacks it');

// ---------------------------------------------------------------------------
section('The rules a manifest is held to');
// ---------------------------------------------------------------------------

function msf_problems(array $manifest, ?array $released) {
	return ComponentBase::security_fixes_problems($manifest, $released);
}
function msf_has(array $problems, string $needle) {
	foreach ($problems as $p) { if (strpos($p, $needle) !== false) { return true; } }
	return false;
}

$released = array('version' => '0.8.7', 'security_fixes' => array('0.8.5' => 'An older hole'));
$good = array('version' => '0.8.8', 'security_fixes' => array('0.8.5' => 'An older hole', '0.8.8' => 'A booking could be read without signing in'));
check(msf_problems($good, $released) === array(), 'a new entry at the raised version passes', json_encode(msf_problems($good, $released)));
check(msf_problems(array('version' => '0.8.7'), $released) !== array() && msf_has(msf_problems(array('version' => '0.8.7'), $released), 'is gone'),
	'a released entry taken out is a problem');
$reworded = $good; $reworded['security_fixes']['0.8.5'] = 'An older hole, reworded';
check(msf_has(msf_problems($reworded, $released), 'another line'), 'a released entry reworded is a problem');
// The race: the author marked 0.8.7, and 0.8.7 went out meanwhile without the fix.
$raced = array('version' => '0.8.7', 'security_fixes' => array('0.8.5' => 'An older hole', '0.8.7' => 'A booking could be read without signing in'));
check(msf_has(msf_problems($raced, $released), 'already released without it'), 'a new entry at the released version is a problem');
$below = $good; $below['security_fixes']['0.8.6'] = 'A late mark for an old fix';
check(msf_has(msf_problems($below, $released), '"0.8.6" is new'), 'and so is a new entry below it: a late mark names the next version');
$above = $good; $above['security_fixes']['0.8.9'] = 'A fix for a version not reached';
check(msf_has(msf_problems($above, $released), "above this manifest's version 0.8.8"), 'a new entry above the manifest\'s version is a problem');
$two = array('version' => '0.8.9', 'security_fixes' => array('0.8.5' => 'An older hole', '0.8.8' => 'First', '0.8.9' => 'Second'));
check(msf_problems($two, $released) === array(), 'two fixes between two releases both pass');

// A package renumbered downward since the last release: "above the last
// released version" cannot hold, so that half is left out. The other stays.
$after_renumber = array('version' => '0.8.7', 'security_fixes' => array('0.8.7' => 'A booking could be read without signing in'));
check(msf_problems($after_renumber, array('version' => '1.3.5')) === array(), 'a renumbered package may mark a version below the last released one');
$after_renumber['security_fixes']['0.8.8'] = 'Not reached';
check(msf_has(msf_problems($after_renumber, array('version' => '1.3.5')), "above this manifest's version"), 'but still not one above its own version');
// A released entry above the manifest's version (the number went down) is
// not a problem: it has to stay.
$kept = array('version' => '0.8.6', 'security_fixes' => array('1.3.6' => 'From before the renumbering'));
check(msf_problems($kept, array('version' => '1.3.7', 'security_fixes' => array('1.3.6' => 'From before the renumbering'))) === array(),
	'a released entry above a lowered version stays without complaint');

check(msf_problems($raced, null) === array(), 'with no last release known, only the form is checked');
check(msf_has(msf_problems(array('version' => '1.0.0', 'security_fixes' => array('1.0' => 'x')), null), 'not three whole numbers'), 'and a malformed entry is named');
check(msf_problems(array('version' => '1.0.0', 'security_fixes' => 'yes'), null) === array('security_fixes is not a list of version: line'), 'a key that is not a list is named');
check(msf_problems(array('version' => '1.0.1', 'security_fixes' => array('1.0.1' => 'x')), array()) === array(), 'a package the last release did not hold: its entries are all new');
check(msf_has(msf_problems(array('version' => '1.0.1', 'security_fixes' => array('1.0.2' => 'x')), array()), "above this manifest's version"),
	'and still not above its version');

// ---------------------------------------------------------------------------
section('Every manifest in the tree');
// ---------------------------------------------------------------------------

// The last release: the newest commit in HEAD's history that changed VERSION
// (a Release commit writes it). Each manifest is read from that commit.
$repo = PathHelper::getSiteRoot();
$release = null;
if (ReleaseCommit::head($repo) !== null) {
	$log = ReleaseCommit::git($repo, array('log', '-1', '--format=%H', '--', 'public_html/VERSION'));
	$found = trim((string)($log['out'][0] ?? ''));
	if ($log['exit'] === 0 && preg_match('/^[0-9a-f]{40}$/', $found) === 1) {
		$release = $found;
	}
}
if ($release === null) {
	harness_skip('each manifest against the last release', 'this box has no git history: only the form of each entry is checked');
}

// The manifests that release held, listed once. A package it did not hold
// is new, and only then is "nothing was released" the answer: one it held
// that cannot be read from it is a failure, never a quiet "not held", which
// would switch the kept-and-not-reworded rule off for that package.
$held = array();
if ($release !== null) {
	$listed = ReleaseCommit::gitAnswer($repo, array('ls-tree', '-r', '-z', '--name-only', $release, '--', 'public_html/plugins', 'public_html/theme'));
	if ($listed['exit'] !== 0) {
		check(false, 'the last release lists its files', implode(' ', $listed['said']));
	}
	foreach (explode("\0", $listed['answer']) as $listed_path) {
		if (preg_match('#^public_html/(plugins|theme)/[^/]+/(plugin|theme)\.json$#', $listed_path) === 1) {
			$held[$listed_path] = true;
		}
	}
	check(count($held) > 0, 'the last release holds manifests (' . count($held) . ')');
}

$unread_released = array();
$read_released = function (string $rel) use ($repo, $release, $held, &$unread_released) {
	if ($release === null) {
		return null;
	}
	if (!isset($held[$rel])) {
		return array();   // the last release did not hold this package
	}
	$shown = ReleaseCommit::gitAnswer($repo, array('show', $release . ':' . $rel));
	$decoded = $shown['exit'] === 0 ? json_decode($shown['answer'], true) : null;
	if (!is_array($decoded)) {
		$unread_released[] = $rel;
		return null;      // rule 1 only; the failure is reported below
	}
	return $decoded;
};

$read = 0;
$against = 0;
$all_problems = array();
foreach (array('plugins' => harness_plugin_manifests(), 'theme' => harness_theme_manifests()) as $folder => $manifests) {
	foreach ($manifests as $path => $manifest) {
		if (!is_array($manifest)) {
			continue;   // manifest_licensing says a manifest must parse
		}
		$read++;
		$name = basename(dirname($path));
		$released_manifest = $read_released('public_html/' . $folder . '/' . $name . '/' . basename($path));
		if ($released_manifest !== null && $released_manifest !== array()) {
			$against++;
		}
		foreach (ComponentBase::security_fixes_problems($manifest, $released_manifest) as $problem) {
			$all_problems[] = $folder . '/' . $name . ': ' . $problem;
		}
	}
}
check($read > 0, "manifests were read ($read)");
check($all_problems === array(), 'every security_fixes entry is well formed, kept, and names a version that is not yet released',
	implode("\n", $all_problems));
if ($release !== null) {
	check($against > 0, "and they were read against the last release ($against at " . substr($release, 0, 9) . ')');
	check($unread_released === array(), 'every manifest the last release held could be read from it', implode(', ', $unread_released));
}

harness_finish();
