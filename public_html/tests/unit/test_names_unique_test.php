<?php
/** @joinery-test
 * name: test_names_unique
 * tier: safe
 * env: any
 * needs: []
 * parallel: true
 * covers: [public_html/tests/**, public_html/plugins/**_test.php, public_html/plugins/**_gate.sh]
 */
/**
 * Every declared test has a name no other test has. A run is reported, timed
 * and picked out (--only=, --filter=, the dashboard, the run records' medians)
 * by name: two tests sharing one read as one test, and the slower one's time
 * is charged to both.
 *
 * Run: php tests/unit/test_names_unique_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/discovery.php');
harness_boot();

$root = PathHelper::getRootDir();
$found = harness_discover($root);

section('Test names');
$by_name = array();
foreach ($found['declared'] as $t) {
	$name = (string)($t['meta']['name'] ?? '');
	$by_name[$name][] = harness_rel($t['path'], $root);
}
check(count($found['declared']) > 100, 'discovery finds the test estate', count($found['declared']) . ' declared');
check(!isset($by_name['']), 'every declared test names itself', isset($by_name['']) ? implode(', ', $by_name['']) : '');
$shared = array();
foreach ($by_name as $name => $paths) {
	if ($name !== '' && count($paths) > 1) $shared[] = $name . ' (' . implode(', ', $paths) . ')';
}
check(!$shared, 'no two tests share a name', implode('; ', $shared));

harness_finish();
