<?php
/** @joinery-test
 * name: runner_root_suites
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/tests/**, public_html/plugins/**]
 */
/**
 * A root test run starts its suites as the web user.
 *
 * The deploy tier runs as root inside every upgrade and every publish. A suite
 * loads the site and every active plugin's start-up file, so the runner hands
 * each one to the web user (run_one_start(), runner_suite_command()). A suite
 * that declares `needs: [root]` is the exception, and the list of those is
 * read here: a new one is a decision somebody makes in this file, never a
 * header nobody noticed.
 *
 * The switch itself needs root to run, which no development tier is; it is
 * rehearsed on a test server (docs/testing.md). This suite holds the wiring.
 *
 * Run: php tests/run.php --only=tests/unit/runner_root_suites_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** Every suite that stays root under a root runner, by path under public_html. */
$ROOT_SUITES = array(
	'tests/security/read_only_tree_gate.sh',
);

$root = rtrim(PathHelper::getRootDir(), '/');
$runner = (string)file_get_contents($root . '/tests/run.php');
$launch = (string)file_get_contents($root . '/tests/lib/launch.php');

section('The runner hands a suite to the web user');

$body = '';
if (preg_match('/^function runner_suite_command\(.*?^}/ms', $launch, $m)) {
	$body = $m[0];
}
check($body !== '', 'tests/lib/launch.php has runner_suite_command()');
check(strpos($body, 'DeploymentHelper::asWebUser(') !== false, 'it switches through DeploymentHelper::asWebUser()');
check((bool)preg_match('/refused\'\]\s*!==\s*\'\'.*?exit 1/s', $body), 'a refused switch fails the suite and does not run it');
check((bool)preg_match('/in_array\(\'root\',\s*\$d\[\'meta\'\]\[\'needs\'\]/', $body), 'only a suite that declares the root need stays root');
check(substr_count($launch, 'proc_open(') === 1 && substr_count($launch, 'runner_suite_command(') === 2,
	'the one place a suite is started builds its command there');
check(substr_count($runner, 'proc_open(') === 1 && strpos($runner, "' --lane-worker'") !== false,
	'tests/run.php starts one process itself, the test-db lane worker');
check((bool)preg_match('/case \'root\':.*?runner_is_root\(\)/s', $runner), 'the root need is met only for a root runner');

section('The suites that stay root');

require_once($root . '/tests/lib/discovery.php');
$found = array();
$tiers = array();
foreach (harness_discover($root)['declared'] as $d) {
	if (in_array('root', (array)($d['meta']['needs'] ?? array()), true)) {
		$rel = harness_rel($d['path'], $root);
		$found[] = $rel;
		$tiers[$rel] = (string)$d['meta']['tier'];
	}
}
sort($found);
$want = $ROOT_SUITES;
sort($want);
check($found === $want, 'the suites declaring needs: [root] are the ones listed here'
	. ($found === $want ? '' : ' (found: ' . implode(', ', $found) . ')'));
foreach ($found as $rel) {
	check($tiers[$rel] === 'deploy', $rel . ' is in the deploy tier, the only one a root runner takes');
}

harness_finish();
