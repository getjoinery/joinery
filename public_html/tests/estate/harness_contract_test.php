<?php
/** @joinery-test
 * name: harness_contract
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 */
/**
 * Standing gate on the shape of the test estate itself (read-only, no DB).
 *
 * Some ways of writing a test are wrong in a way the test cannot report,
 * because the failure mode is the test lying about its own result. Those
 * cannot be caught by running the suite — only by reading it. This does that,
 * over every declared test, so the shape is enforced rather than remembered.
 *
 * 1. harness_finish() must never be called from inside a finally block.
 *    harness_finish() ends in exit(). Reached while an exception is unwinding,
 *    it terminates the process before the throw can surface — so the run
 *    reports PASS on however many checks happened to complete, and a suite that
 *    silently shrank to a third of its size looks exactly like a passing one.
 *    Put cleanup in the finally and harness_finish() after the try.
 *
 * 2. Every declared PHP test must call harness_finish() at least once, or it
 *    never emits the result contract the runner reads.
 *
 * 3. A file that looks like a test must declare itself with an @joinery-test
 *    header, or it is invisible to the runner while looking covered.
 *
 * 4. A suite the runner puts beside others (tier test-db, or `parallel: true`)
 *    may not write a fixture into the real plugins/ or theme/ folder, and a
 *    test-db suite may not walk the tree, unless it says `alone: true`. A walk
 *    that listed a folder just before it went crashes, and a suite that finds
 *    plugins by itself judges the fixture as if it were ours.
 *
 * 5. harness_split_batches() keeps what must not meet apart.
 *
 * Run: php tests/run.php safe --filter=harness_contract
 *
 * @version 1.1 - `alone: true`: the split, and which suites must say it
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/batches.php');
harness_boot();

/** Every *_test.php in the estate, repo-relative. */
function hc_test_files(): array {
	$root = dirname(__DIR__, 1);            // …/public_html/tests
	$public = dirname($root);               // …/public_html
	$roots = array($root, $public . '/plugins');
	$out = array();
	foreach ($roots as $dir) {
		if (!is_dir($dir)) continue;
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
		foreach ($it as $file) {
			if (substr($file->getFilename(), -9) !== '_test.php') continue;
			$out[] = str_replace($public . '/', '', $file->getPathname());
		}
	}
	sort($out);
	return $out;
}

/**
 * Lines where $function is called lexically inside a finally block.
 *
 * Token-based rather than regex: a finally body spans nested braces, strings
 * and comments, and a regex over that reports whatever it feels like.
 */
function hc_calls_inside_finally(string $source, string $function): array {
	$tokens = token_get_all($source);
	$depth = 0;
	$finally_depths = array();
	$pending_finally = false;
	$hits = array();

	foreach ($tokens as $token) {
		if (is_array($token)) {
			if ($token[0] === T_FINALLY) {
				$pending_finally = true;
			} elseif ($token[0] === T_STRING && $token[1] === $function && !empty($finally_depths)) {
				$hits[] = $token[2];
			}
			continue;
		}
		if ($token === '{') {
			$depth++;
			if ($pending_finally) {
				$finally_depths[] = $depth;
				$pending_finally = false;
			}
		} elseif ($token === '}') {
			if (!empty($finally_depths) && end($finally_depths) === $depth) {
				array_pop($finally_depths);
			}
			$depth--;
		}
	}
	return $hits;
}

/**
 * Why a suite must run alone, or '' when it need not: it is put beside others
 * and its source writes into the real tree, or walks it.
 */
function hc_must_run_alone(string $source, array $meta): string {
	$lane = $meta['tier'] === 'test-db';
	if (!$lane && empty($meta['parallel'])) return '';
	$writes = preg_match('/\b(?:mkdir|file_put_contents|copy|rename|symlink)\s*\(/', $source)
		&& preg_match('/getIncludePath\(\s*[\'"](?:plugins|theme)\/[\'"]\s*\./', $source);
	if ($writes || preg_match('/\bsandbox_fixture_plugin\s*\(/', $source)) return 'writes into the real tree';
	if ($lane && preg_match('/\bnew\s+RecursiveDirectoryIterator\b/', $source)) return 'walks folders in the test-db lane';
	return '';
}

$public_root = dirname(dirname(__DIR__));
$files = hc_test_files();

section('The estate is discoverable');
check(count($files) > 50, 'found the test files to inspect', count($files) . ' file(s)');

section('harness_finish() is never called from a finally block');
$offenders = array();
$missing_finish = array();
$undeclared = array();
$must_be_alone = array();

foreach ($files as $rel) {
	$source = @file_get_contents($public_root . '/' . $rel);
	if ($source === false) continue;

	$in_finally = hc_calls_inside_finally($source, 'harness_finish');
	if (!empty($in_finally)) {
		$offenders[] = $rel . ':' . implode(',', $in_finally);
	}

	$declared = strpos($source, '@joinery-test') !== false;
	if (!$declared) {
		$undeclared[] = $rel;
		continue;   // an undeclared file is reported once, not twice
	}
	if (strpos($source, 'harness_finish(') === false) {
		$missing_finish[] = $rel;
	}
	$meta = harness_parse_metadata($public_root . '/' . $rel);
	if ($meta !== null && !$meta['alone'] && ($why = hc_must_run_alone($source, $meta)) !== '') {
		$must_be_alone[] = $rel . ' (' . $why . ')';
	}
}

check(empty($offenders),
	'no test finishes from inside a finally, where the exit() would swallow a throw',
	implode('; ', $offenders));

section('Every declared test emits the result contract');
check(empty($missing_finish),
	'every declared PHP test calls harness_finish()',
	implode('; ', $missing_finish));

section('Nothing that looks like a test is invisible to the runner');
check(empty($undeclared),
	'every *_test.php carries an @joinery-test header',
	implode('; ', $undeclared));

section('A suite that writes into the real tree, or walks it from the lane, runs alone');
check(empty($must_be_alone), 'every such suite says alone: true', implode('; ', $must_be_alone));
$lane_meta = array('tier' => 'test-db', 'parallel' => false);
$pool_meta = array('tier' => 'safe', 'parallel' => true);
$db_meta = array('tier' => 'db', 'parallel' => false);
$writer = "mkdir(PathHelper::getInclude" . "Path('plugins/' . \$name));";
check(hc_must_run_alone($writer, $lane_meta) !== '' && hc_must_run_alone($writer, $pool_meta) !== ''
	&& hc_must_run_alone($writer, $db_meta) === '', 'a fixture plugin is caught in the lane and the pool, and is fine in the serial batch');
check(hc_must_run_alone('$x = new Recursive' . 'DirectoryIterator($root);', $lane_meta) !== ''
	&& hc_must_run_alone('$x = new Recursive' . 'DirectoryIterator($root);', $pool_meta) === '',
	'a walk is caught in the lane only: the pool ends before the serial batch writes anything');

section('The runner keeps apart what must not meet');
$rec = function (string $name, string $tier, bool $parallel = false, bool $alone = false): array {
	return array('path' => $name, 'meta' => array('name' => $name, 'tier' => $tier, 'parallel' => $parallel, 'alone' => $alone));
};
$names = function (array $list): string { return implode(',', array_column($list, 'path')); };
$mixed = array($rec('s1', 'safe'), $rec('t1', 'test-db'), $rec('a1', 'test-db', false, true), $rec('p1', 'safe', true),
	$rec('d1', 'db'), $rec('t2', 'test-db'), $rec('a2', 'safe', false, true));
$b = harness_split_batches($mixed, true);
check($names($b['lane']) === 't1,t2' && $names($b['pool']) === 'p1' && $names($b['serial']) === 's1,d1' && $names($b['alone']) === 'a1,a2' && !$b['refused'],
	'lane, pool, serial batch, and the ones that run alone', json_encode(array_map($names, $b)));
$b = harness_split_batches($mixed, false);
check(!$b['lane'] && !$b['pool'] && $names($b['serial']) === 's1,t1,p1,d1,t2' && $names($b['alone']) === 'a1,a2',
	'with --serial or --only nothing is beside anything, and the order is kept', json_encode(array_map($names, array_diff_key($b, array('refused' => 1)))));
$b = harness_split_batches(array($rec('a1', 'test-db', false, true), $rec('s1', 'safe')), true);
check(!$b['lane'] && $names($b['serial']) === 's1' && $names($b['alone']) === 'a1', 'a run whose only test-db suite runs alone starts no lane');
$b = harness_split_batches(array($rec('t1', 'test-db'), $rec('t2', 'test-db')), true);
check(!$b['lane'] && $names($b['serial']) === 't1,t2', 'a run of nothing but lane suites runs them here');
$b = harness_split_batches(array($rec('x', 'safe', true, true), $rec('y', 'db', true)), true);
check(count($b['refused']) === 2 && !$b['alone'] && !$b['pool'] && !$b['serial'], 'alone with parallel, and parallel outside the safe tier, are refused by name');
$header = tempnam(sys_get_temp_dir(), 'hc-');
file_put_contents($header, "<?php\n/** @joinery-test\n * name: x\n * tier: test-db\n * alone: true\n * env: dev-only\n */\n");
$parsed = harness_parse_metadata($header);
unlink($header);
check($parsed['alone'] === true && $parsed['env'] === 'dev-only', 'the header line is read, and the lines after it still are');

harness_finish();
?>
