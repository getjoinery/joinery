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
 * A root runner also leaves the site's cache/ alone, which is the web user's:
 * no record of the run, no tidying, and nothing read there. That half runs for
 * real, in a made-up site with one made-up suite.
 *
 * Run: php tests/run.php --only=tests/unit/runner_root_suites_test.php
 *
 * @version 1.1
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
// The function itself, asked as a root runner would ask it.
eval('namespace RootRunner; function runner_is_root() { return true; }
class DeploymentHelper { static function asWebUser($c, $r) { return array("refused" => "", "command" => "as the web user: $c"); } } ' . $body);
$started = function (string $path, array $needs): string { return \RootRunner\runner_suite_command(array('path' => $path, 'meta' => array('needs' => $needs)), '/site/public_html', 'it'); };
check($started('/site/public_html/tests/a_gate.sh', array('root')) === 'exec it', 'one of core\'s own does');
check($started('/site/public_html/tests/a_gate.sh', array()) === 'as the web user: it', 'without the need it does not');
check($started('/site/public_html/plugins/p/tests/a_gate.sh', array('root')) === 'as the web user: it', 'and a plugin\'s never does, whatever it declares');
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

section('A deploy run leaves cache/ alone');

$site = harness_owned_scratch_dir('deploy_run');
$ph = $site . '/public_html';
mkdir($ph . '/tests', 0700, true);
mkdir($site . '/cache/tests/runs', 0700, true);
foreach (array('tests/run.php', 'tests/lib', 'includes', 'data', 'permissions.json') as $part) {
	exec('cp -r ' . escapeshellarg($root . '/' . $part) . ' ' . escapeshellarg($ph . '/' . $part));
}
// No settings and no database: a deploy run needs neither to start a shell gate.
file_put_contents($ph . '/includes/Globalvars.php', "<?php\nclass Globalvars { private static \$i; static function get_instance() { return self::\$i ??= new self; }"
	. " function get_setting(\$n, ...\$x) { return null; } function __get(\$n) { return null; } }\n");
file_put_contents($ph . '/includes/DbConnector.php', "<?php\nclass DbConnector { static function get_instance() { throw new Exception('no database here'); } }\n");
file_put_contents($ph . '/tests/made_up_gate.sh', "#!/bin/bash\n# @joinery-test\n# name: made_up_gate\n# tier: deploy\n# env: any\n# needs: []\n"
	. "echo '  PASS: it ran'\n");
mkdir($ph . '/plugins/made_up/tests', 0700, true);
file_put_contents($ph . '/plugins/made_up/tests/plugins_own_gate.sh', "#!/bin/bash\n# @joinery-test\n# name: plugins_own_gate\n# tier: deploy\n# env: any\n# needs: []\n"
	. "echo '  PASS: it ran'\n");
// What earlier runs of other tiers left: a record past its time, a function set nobody names, a map.
file_put_contents($site . '/cache/tests/runs/20200101T000000Z-1.json', '{"tree":"made up"}');
file_put_contents($site . '/cache/tests/runs/20200101T000000Z-1.jsonl', '');
mkdir($site . '/cache/test_fnsets');
file_put_contents($site . '/cache/test_fnsets/' . str_repeat('a', 40) . '.json', '[]');
foreach (array('tests/runs/20200101T000000Z-1.json', 'tests/runs/20200101T000000Z-1.jsonl', 'test_fnsets/' . str_repeat('a', 40) . '.json') as $f) {
	touch($site . '/cache/' . $f, strtotime('2020-01-01'));
}
// The map is a pipe nobody writes to: a run that reads it waits for ever.
exec('mkfifo ' . escapeshellarg($site . '/cache/test_coverage_map.json'));
$in_cache = function () use ($site) {
	$seen = array();
	exec('find ' . escapeshellarg($site . '/cache') . " -printf '%P %y %s %T@\\n' | sort", $seen);
	return $seen;
};
$before = $in_cache();
$said = array();
$code = 1;
exec('cd ' . escapeshellarg($site) . ' && timeout 20 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ph . '/tests/run.php') . ' deploy 2>&1', $said, $code);
$said = implode("\n", $said);
check($code === 0 && (bool)preg_match('/^\s+PASS made_up_gate\b/m', $said), 'the run ends and its suite ran and passed', 'exit ' . $code . ': ' . substr($said, -300));
check(strpos($said, 'plugins_own_gate') === false, 'a plugin\'s suite is no part of a deploy run', substr($said, -300));
$moved = array_merge(array_diff($before, $in_cache()), array_diff($in_cache(), $before));
check(count($before) === 8 && $moved === array(), 'nothing in cache/ was made, changed or removed', implode('; ', $moved));
check(strpos($said, 'Run record:') === false, 'and it names no record');

section('The suite that stays root writes nothing in static_files itself');

// Its part about static_files, run over a made-up folder that only as_web()
// may write, with stand-ins for the web server and the site's own name.
$gate = (string)file_get_contents($root . '/tests/security/read_only_tree_gate.sh');
$from = strpos($gate, "\nIN_DEPLOY_VERIFY=");
$to = strpos($gate, "\necho \"== the runner refuses an installer");
$maker = preg_match('/^web_makes\(\) .*$/m', $gate, $m) ? $m[0] : '';
check($from !== false && $to !== false && $to > $from, 'the part is found');
$sf = $site . '/static_files';
mkdir($sf);
mkdir($site . '/elsewhere');
file_put_contents($site . '/part.sh', "set -u\nSITE=" . escapeshellarg($site) . "; ROOT=\"\$SITE/public_html\"\n"
	. 'php() { echo made-up.example; }; ask_site() { : > "$2"; echo 403; }' . "\n"
	. 'as_web() { chmod 700 "$SITE/static_files"; "$@" 2>/dev/null; local rc=$?; chmod 500 "$SITE/static_files"; return $rc; }' . "\n"
	. 'chk() { if [ "$2" = "$3" ]; then echo "PASS $1"; else echo "FAIL $1"; fi; }' . "\n"
	. $maker . "\n" . substr($gate, $from, $to - $from));
$part = function () use ($site, $sf) {
	$said = array();
	chmod($sf, 0500);
	exec('bash ' . escapeshellarg($site . '/part.sh') . ' 2>&1', $said);
	chmod($sf, 0700);
	return implode("\n", $said);
};
$left = function () use ($sf) { return array_values(array_diff(scandir($sf), array('.', '..'))); };
$said = $part();
check(substr_count($said, 'PASS') === 6 && strpos($said, 'FAIL') === false && $left() === array(), 'both probes are made and removed as the web user', $said);
symlink($site . '/elsewhere/new', $sf . '/.htaccess');
$said = $part();
check(scandir($site . '/elsewhere') === array('.', '..') && $left() === array('.htaccess'), 'a name that is taken is left alone, and so is what it points to');
check((bool)preg_match('/^FAIL .*\.htaccess/m', $said), 'and the gate fails, rather than say nothing', $said);

harness_finish();
