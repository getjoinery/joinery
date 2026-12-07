<?php
/** @joinery-test
 * name: covers_globs_resolve
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/tests/**]
 */
/**
 * A covers: glob is only worth its line if it names a file: selection compares
 * it, as written, against the repository-relative paths a change touched, so a
 * glob that matches nothing never selects its suite and the suite is reused
 * across edits to what it tests. The header parser resolves both forms authors
 * write (the site root's and public_html's); this suite checks that resolution,
 * then that every covers: path every declared test carries exists (for a
 * glob, the folder it is fixed to).
 *
 * Run: php tests/unit/covers_globs_resolve_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/discovery.php');
harness_boot();

section('Both written forms resolve to the repository-relative path');

check(harness_covers_resolve('includes/PathHelper.php') === 'public_html/includes/PathHelper.php',
	'a public_html-relative file gains the public_html/ prefix');
check(harness_covers_resolve('public_html/includes/PathHelper.php') === 'public_html/includes/PathHelper.php',
	'a repository-relative public_html path is left as written');
check(harness_covers_resolve('maintenance_scripts/install_tools/*.sh') === 'maintenance_scripts/install_tools/*.sh',
	'a site-root glob is left as written');
check(harness_covers_resolve('../maintenance_scripts/install_tools/install.sh') === 'maintenance_scripts/install_tools/install.sh',
	'a leading ../ (public_html\'s parent) is dropped');
check(harness_covers_resolve('plugins/**composer.json') === 'public_html/plugins/**composer.json',
	'a glob whose fixed part exists only under public_html/ gains the prefix');

section('Every covers: path in the tree points at a real place');

$site_root = dirname(__DIR__, 3) . '/';
$tests = harness_discover(dirname(__DIR__, 2));
$tests = $tests['declared'] ?? $tests;
$globs = 0;
$dead = array();
foreach ($tests as $t) {
	foreach ($t['meta']['covers'] ?? array() as $g) {
		$globs++;
		// An exact path must exist. A glob may match nothing yet (a plugin
		// composer.json that no plugin has today), but the folder it is fixed
		// to must: a glob written from the wrong starting folder fails here.
		$star = strpos($g, '*');
		$fixed = $star === false ? $g : substr($g, 0, (int)strrpos(substr($g, 0, $star), '/'));
		if ($fixed === '' || !file_exists($site_root . $fixed)) $dead[] = $t['path'] . ' -> ' . $g;
	}
}
check($globs > 0, 'the tree declares covers: globs to check', $globs . ' globs');
check($dead === array(), 'every covers: path exists, and every glob\'s fixed folder does (fix the path, or drop a line for a file that is gone)',
	implode('; ', $dead));

harness_finish();
