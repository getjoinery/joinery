<?php
/** @joinery-test
 * name: harness_contract
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 * covers: [public_html/**, sync/Cargo.toml]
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
 *    may not write a fixture into the real plugins/ or theme/ folder, unless it
 *    says `alone: true`. One of the serial batch may, so a suite that can run
 *    beside that batch walks folders with tree_walk() (tests/lib/tree_walk.php):
 *    a plain walk that listed a folder just before it went crashes, and judges
 *    a fixture as if it were ours. The pool's PHP suites end before the batch
 *    starts, so they walk as they like.
 *
 * 5. harness_split_batches() keeps what must not meet apart.
 *
 * Run: php tests/run.php safe --filter=harness_contract
 *
 * 6. A shell gate that says `parallel: true` runs beside the serial batch, so it
 *    may not walk the live public_html (a database suite puts fixture plugins
 *    there), sign in to the real database as an administrator, or stop programs
 *    by name; and one that builds with cargo needs `rust`, which is what keeps
 *    two of them apart.
 *
 * 7. What a suite reads without loading is known: every fixture has test code
 *    that names it, and the Drive sync gates cover every crate they build.
 *
 * 8. A suite that calls harness_http_boot() calls harness_boot() as well. Without
 *    it the suite has no name, and one that asks for a page where none can be
 *    served dies without a word, so the runner cannot run it again where one can.
 *
 * @version 1.5 - a suite that asks for pages has started the harness
 * @version 1.4 - every fixture has a reader, and the sync gates name their crates
 * @version 1.4 - a suite that makes a plugin folder through a variable holding the plugins folder is caught too
 * @version 1.3 - every suite that can meet a fixture plugin walks with tree_walk(), not only those of the test-db lane
 * @version 1.2 - what a pooled shell gate may not do, and the runner's order for them
 * @version 1.1 - `alone: true`: the split, and which suites must say it
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/batches.php');
require_once(__DIR__ . '/../lib/discovery.php');
require_once(__DIR__ . '/../lib/coverage.php');  // and with it everyday.php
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
 * and its source writes into the real tree.
 */
function hc_must_run_alone(string $source, array $meta): string {
	$lane = $meta['tier'] === 'test-db';
	if (!$lane && empty($meta['parallel'])) return '';
	$writes = preg_match('/\b(?:mkdir|file_put_contents|copy|rename|symlink)\s*\(/', $source)
		&& preg_match('/getIncludePath\(\s*[\'"](?:plugins|theme)\/[\'"]\s*\./', $source);
	// The same, with the folder's path in a variable first.
	if (!$writes && preg_match_all('/(\$\w+)\s*=\s*PathHelper::get(?:Include|Absolute)Path\(\s*[\'"](?:plugins|theme)\/?[\'"]\s*\)\s*;/', $source, $m)) {
		foreach ($m[1] as $folder) {
			if (preg_match_all('/(\$\w+)\s*=\s*' . preg_quote($folder, '/') . '\s*\./', $source, $under)) {
				foreach ($under[1] as $made) {
					$writes = $writes || preg_match('/\bmkdir\s*\(\s*' . preg_quote($made, '/') . '\b/', $source) === 1;
				}
			}
		}
	}
	if ($writes || preg_match('/\bsandbox_fixture_plugin\s*\(/', $source)) return 'writes into the real tree';
	return '';
}

/** Does this suite set up its web requests without having started the harness? */
function hc_not_started(string $source): bool {
	return preg_match('/^\s*harness_http_boot\(/m', $source) === 1 && preg_match('/^\s*harness_boot\(/m', $source) !== 1;
}

/**
 * Does this suite walk folders its own way where another may be making a plugin? Read
 * over its code, so the name in a string or a comment is not one.
 */
function hc_walks_plainly(string $source, array $meta): bool {
	if (!in_array($meta['tier'], array('safe', 'db', 'test-db'), true) || !empty($meta['parallel']) || !empty($meta['alone'])) return false;
	if (strpos($source, 'RecursiveDirectoryIterator') === false) return false;
	$after_new = false;
	foreach (token_get_all($source) as $token) {
		$id = is_array($token) ? $token[0] : null;
		if ($id === T_WHITESPACE) continue;
		if ($after_new && in_array($id, array(T_STRING, T_NAME_FULLY_QUALIFIED), true) && ltrim($token[1], '\\') === 'RecursiveDirectoryIterator') return true;
		$after_new = $id === T_NEW;
	}
	return false;
}

/** Does this suite work with the plugins of the test database without taking its turn (tests/lib/test_plugins.php)? */
function hc_needs_test_plugins(string $source): bool {
	return harness_switches_database($source) && !harness_holds_test_plugins($source)
		&& preg_match('/\b(?:Plugin|Theme)Manager(?:::getInstance)?\s*\(|\bextends\s+(?:Plugin|Theme)Manager\b|PluginAddressMoves::(?:adoptAll|runOnce)\s*\('
			. '|\b(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+(?:plg_plugins|thm_themes|paw_plugin_area_words)\b/', $source);
}

/**
 * Why a shell gate may not run beside the serial batch, or '' when it may.
 * Read over its commands: a comment line is not one, and neither is a line that
 * writes a stand-in for a program into the gate's own bin folder.
 */
function hc_gate_must_be_serial(string $source, array $meta): string {
	$code = preg_replace('/^\s*#.*$/m', '', $source);
	$live = '["\']?\$\{?(?:ROOT|PUBLIC|PUBLIC_HTML|SITE_ROOT|REPO)\}?(?:\/public_html)?(?:\/plugins|\/theme)?\/?["\']?(?=[\s;|&)]|$)';
	if (preg_match('/(?:^|[;&|(]\s*)(?:cp\s+-\w*[rRa]\w*|rsync|find|tar|grep\s+(?:-\S+\s+)*-\w*r\w*)\s[^|;\n]*' . $live . '/m', $code)) return 'walks the live tree';
	if (preg_match('/(?:^|[;&|(]\s*)grep\s+[^|;\n]*-\w*r\w*\s[^|;\n]*\$\{?ROOT\}?\/public_html"?(?=[\s;|&)]|$)/m', $code)) return 'walks the live tree';
	if (preg_match('/(?:^|[;&|(]\s*)(?:sudo\s+(?:-\S+\s+)*)?(?:createdb|dropdb|psql\s+(?:-\S+\s+)*-U\s*postgres)\b/m', $code)) return 'uses the real database';
	if (preg_match('/(?:^|[;&|(]\s*)(?:killall\b|pkill\s+(?!-P\b))/m', $code)) return 'stops programs by name';
	if (preg_match('/\bcargo\s+(?:build|test|check|run)\b/', $code) && !in_array('rust', $meta['needs'] ?? array(), true)) return 'builds with cargo and does not need rust';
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
$walks_plainly = array();
$not_started = array();
$out_of_turn = array();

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
	if ($meta !== null && hc_walks_plainly($source, $meta)) $walks_plainly[] = $rel;
	if ($meta !== null && hc_not_started($source)) $not_started[] = $rel;
	if ($rel !== 'tests/estate/harness_contract_test.php' && hc_needs_test_plugins($source)) $out_of_turn[] = $rel;
}

check(empty($offenders),
	'no test finishes from inside a finally, where the exit() would swallow a throw',
	implode('; ', $offenders));

section('Every declared test emits the result contract');
check(empty($missing_finish),
	'every declared PHP test calls harness_finish()',
	implode('; ', $missing_finish));

section('A slow suite says what it tests');
$slow_silent = $slow_tier = $unread_lines = array();
foreach (harness_discover($public_root)['declared'] as $d) {
	$rel = harness_rel($d['path'], $public_root);
	if (!empty($d['meta']['unknown'])) $unread_lines[] = $rel . ' (' . implode(', ', $d['meta']['unknown']) . ')';
	if (empty($d['meta']['slow'])) continue;
	if (!in_array($d['meta']['tier'], EVERYDAY_TIERS, true)) $slow_tier[] = $rel . ' (' . $d['meta']['tier'] . ')';
	if (!array_filter($d['meta']['covers'], 'everyday_names_directly')) $slow_silent[] = $rel;
}
check(!$slow_silent, 'each names a file or a whole folder in covers:, so a change to that runs it (tests/lib/everyday.php)', implode('; ', $slow_silent));
check(!$slow_tier, 'and is of a tier a change is tested with: no other one runs unless named', implode('; ', $slow_tier));

section('What a test reads is known to the runner');
$readers = coverage_fixture_readers($public_root);
$orphans = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($public_root . '/tests', FilesystemIterator::SKIP_DOTS)) as $f) {
	$rel = 'public_html/' . substr($f->getPathname(), strlen($public_root) + 1);
	if (($at = strpos($rel, '/fixtures/')) === false) continue;
	$near = substr($rel, 0, $at + 1);
	$name = substr($rel, $at + strlen('/fixtures/'));
	foreach ($readers as $reader => $names) {
		if (coverage_reads_fixture($name, $near === 'public_html/tests/' || strpos($reader, $near) === 0, array($reader => true), $readers)) continue 2;
	}
	$orphans[] = $rel;
}
check(!$orphans, 'every fixture under tests/ has test code that names it, or a change to it would run nothing (coverage_fixture_readers())', implode('; ', $orphans));
$workspace = (string)@file_get_contents(dirname($public_root) . '/sync/Cargo.toml');
$members = preg_match('/^members\s*=\s*\[(.*?)\]/ms', $workspace, $m) && preg_match_all('/"([^"]+)"/', $m[1], $mm) ? $mm[1] : array();
// The Local AI app shares the workspace and has tests of its own; the Drive client uses nothing of it.
$unsaid = array();
foreach (array('sync_engine', 'sync_sim', 'sync_daemon_pacing') as $gate) {
	$covers = harness_parse_metadata($public_root . '/tests/functional/sync/' . $gate . '_gate.sh')['covers'] ?? array();
	foreach (array_diff($members, array('jla')) as $crate) if (!in_array('sync/' . $crate . '/**', $covers, true)) $unsaid[] = $gate . ': sync/' . $crate . '/**';
}
check(count($members) > 5 && !$unsaid, 'the Drive sync gates cover every crate of the workspace they build but jla', implode('; ', $unsaid) ?: count($members) . ' members');

section('Nothing that looks like a test is invisible to the runner');
check(empty($undeclared),
	'every *_test.php carries an @joinery-test header',
	implode('; ', $undeclared));

section('Suites that work with the plugins of the test database take turns');
check(empty($out_of_turn), 'every such suite calls harness_hold_test_plugins()', implode('; ', $out_of_turn));
$uses = "harness_test_mode();\n\$m = PluginManager::getInstance();";
check(hc_needs_test_plugins($uses) && hc_needs_test_plugins('harness_test_mode(); PluginAddressMoves::runOnce();')
	&& hc_needs_test_plugins('harness_test_mode(); $db->exec("UPDATE plg_plugins SET plg_active = 0");')
	&& !hc_needs_test_plugins("harness_hold_test_plugins();\n$uses") && !hc_needs_test_plugins('$m = PluginManager::getInstance();'),
	'one that does not is caught; one that does, or is not on the test database, is fine');
$turn = harness_scratch_dir('hc_turn') . '/turn_test.php';
file_put_contents($turn, "<?php harness_hold_test_plugins();\n");
$limit = function (string $path, ?int $override) { return harness_time_limit(array('path' => $path, 'meta' => array('timeout' => 200)), $override); };
check($limit($turn, null) === 200 + TEST_PLUGINS_WAIT_S && $limit($turn, 50) === 50 + TEST_PLUGINS_WAIT_S && $limit(__DIR__ . '/no_such_test.php', null) === 200
	&& $limit(__DIR__ . '/no_such_test.php', 50) === 50, 'its wait is added to its time limit, and to nobody else\'s');

section('A suite that writes into the real tree from the lane or the pool runs alone');
check(empty($must_be_alone), 'every such suite says alone: true', implode('; ', $must_be_alone));
$lane_meta = array('tier' => 'test-db', 'parallel' => false);
$pool_meta = array('tier' => 'safe', 'parallel' => true);
$db_meta = array('tier' => 'db', 'parallel' => false);
$writer = "mkdir(PathHelper::getInclude" . "Path('plugins/' . \$name));";
check(hc_must_run_alone($writer, $lane_meta) !== '' && hc_must_run_alone($writer, $pool_meta) !== ''
	&& hc_must_run_alone($writer, $db_meta) === '', 'a fixture plugin is caught in the lane and the pool, and is fine in the serial batch');

$writer = '<?php $plugins = PathHelper::getAbsolute' . 'Path("plugins"); $tmp = $plugins . "/zz_x"; mkdir($tmp, 0777, true);';
$reader = '<?php $plugins = PathHelper::getAbsolute' . 'Path("plugins"); $one = $plugins . "/boards"; mkdir($scratch, 0777, true);';
check(hc_must_run_alone($writer, $pool_meta) !== '' && hc_must_run_alone($reader, $pool_meta) === '',
	'and so is one made through a variable that holds the folder, not one that only reads it');

section('A suite that can meet a fixture plugin walks with tree_walk()');
check(empty($walks_plainly), 'none of them walks folders its own way (tests/lib/tree_walk.php)', implode('; ', $walks_plainly));
$plain = '<?php $x = new \RecursiveDirectoryIterator($root);';
check(hc_walks_plainly($plain, $lane_meta) && hc_walks_plainly($plain, $db_meta) && !hc_walks_plainly($plain, $pool_meta) && !hc_walks_plainly($plain, array('alone' => true) + $db_meta),
	'a plain walk is caught in the lane and the batch, not in the pool, which ends before the batch writes anything, nor in a suite that runs alone');
check(!hc_walks_plainly('<?php // new RecursiveDirectoryIterator' . "\n" . '$s = "new RecursiveDirectoryIterator(1)"; foreach (tree_walk($root) as $f) {}', $db_meta),
	'the name in a comment or a string is not a walk');

section('A suite that asks for pages has started the harness');
check(empty($not_started), 'every suite that calls harness_http_boot() calls harness_boot()', implode('; ', $not_started));
check(hc_not_started("<?php\nharness_http_boot(\$argv);\n") && !hc_not_started("<?php\nharness_boot();\nharness_http_boot(\$argv);\n"),
	'one that does not is caught, one that does is fine');

require_once(__DIR__ . '/../lib/tree_walk.php');
$tw = harness_scratch_dir('harness_contract') . '/walk-' . getmypid();
harness_defer(function () use ($tw) { harness_remove_tree($tw); });
foreach (array('plugins/ours', 'plugins/goes/deep', 'plugins/fixture', 'plugins/sandboxed/src', 'theme/fixture', 'theme/ours') as $d) mkdir("$tw/$d", 0755, true);
foreach (array('plugins/ours/plugin.json' => '{"description":"One of ours"}', 'plugins/goes/deep/a.php' => '', 'plugins/fixture/plugin.json' => '{"description":"Harness fixture; safe to delete"}',
	'plugins/sandboxed/manifest.json' => '{"title":"HarnessTest x"}', 'plugins/sandboxed/src/bad.php' => '', 'theme/fixture/theme.json' => '{"description":"Harness fixture; safe to delete"}',
	'theme/ours/theme.json' => '{}', 'a.php' => '') as $f => $text) file_put_contents("$tw/$f", $text);
$walked = function (iterable $walk) use ($tw): array {
	$seen = array();
	foreach ($walk as $f) $seen[] = substr($f->getPathname(), strlen($tw) + 1);
	sort($seen);
	return $seen;
};
$ours = array('a.php', 'plugins/goes/deep/a.php', 'plugins/ours/plugin.json', 'theme/ours/theme.json');
check($walked(tree_walk($tw)) === $ours, 'tree_walk() finds every file but those of a throwaway plugin or theme', json_encode($walked(tree_walk($tw))));
check($walked(tree_walk($tw . '/plugins/fixture')) === array('plugins/fixture/plugin.json'), 'asked for such a folder itself, it walks it');
check($walked(tree_walk($tw, RecursiveIteratorIterator::LEAVES_ONLY, function ($f) { return $f->getFilename() !== 'plugins'; })) === array('a.php', 'theme/ours/theme.json'),
	'a folder the caller does not want is not entered');
// Each folder goes the moment the walk is told of it, before it can be opened.
$vanishing = function ($f) use ($tw) {
	if ($f->getFilename() === 'goes') harness_remove_tree($tw . '/plugins/goes');
	return true;
};
$crash = '';
try { $left = $walked(tree_walk($tw, RecursiveIteratorIterator::LEAVES_ONLY, $vanishing)); } catch (Throwable $e) { $left = null; $crash = $e->getMessage(); }
check($left === array('a.php', 'plugins/ours/plugin.json', 'theme/ours/theme.json'), 'a folder that goes between being listed and being opened is passed over', $crash !== '' ? $crash : json_encode($left));

section('A shell gate that runs beside the serial batch shares nothing with it');
$gates = array_filter(harness_discover($public_root)['declared'], 'harness_is_shell_gate');
$pooled = array_filter($gates, function (array $d): bool { return !empty($d['meta']['parallel']); });
$shares = array();
foreach ($pooled as $d) {
	$why = hc_gate_must_be_serial((string)file_get_contents($d['path']), $d['meta']);
	if ($why !== '') $shares[] = harness_rel($d['path'], $public_root) . ' (' . $why . ')';
}
check(count($pooled) > 50, 'the pool has shell gates to read', count($pooled) . ' of ' . count($gates));
check(empty($shares), 'no pooled gate walks the live tree, uses the real database or stops programs by name', implode('; ', $shares));
$why = function (string $line, array $needs = array()): string { return hc_gate_must_be_serial("#!/bin/bash\n" . $line . "\n", array('needs' => $needs)); };
check($why('cp -r "$ROOT/public_html" "$T/"') !== '' && $why('for f in $(grep -rl x "$ROOT/maintenance_scripts" "$ROOT/public_html" 2>/dev/null); do') !== ''
	&& $why('find "$ROOT/public_html/plugins" -name x') !== '', 'a copy, a search and a find over the live tree are caught');
check($why('cp -r "$ROOT/maintenance_scripts/install_tools" "$T/"') === '' && $why('cp "$ROOT/public_html/includes/X.php" "$T/"') === ''
	&& $why('# find "$ROOT/public_html"') === '', 'copying the tools or one file, or a comment, is fine');
check($why('psql -U postgres -c "SELECT 1"') !== '' && $why('sudo -n createdb x') !== '' && $why('cat > "$T/bin/psql" <<EOF') === '',
	'the real database is caught, and a stand-in for psql is not');
check($why('pkill -f server') !== '' && $why('killall x') !== '' && $why('pkill -P "$pid"') === '', 'stopping by name is caught; stopping the gate\'s own children is not');
check($why('nice -n 19 cargo test') !== '' && $why('nice -n 19 cargo test', array('rust')) === '', 'a cargo build needs rust');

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
// Two suites on the test database at once meet in its rows, whatever their tiers are.
$switches = sys_get_temp_dir() . '/hc_switches_' . getmypid() . '_test.php';
file_put_contents($switches, "<?php\nharness_test_mode();\n");
harness_defer(function () use ($switches) { @unlink($switches); });
$b = harness_split_batches(array($rec('s1', 'safe'), $rec($switches, 'db'), $rec('t1', 'test-db'), $rec('d1', 'db')), true);
check($names($b['after_lane']) === $switches && $names($b['serial']) === 's1,d1' && $names($b['lane']) === 't1',
	'a db suite that switches to the test database waits for the lane', json_encode(array_map($names, $b)));
$b = harness_split_batches(array($rec('s1', 'safe'), $rec($switches, 'db'), $rec('d1', 'db')), true);
check(!$b['after_lane'] && $names($b['serial']) === 's1,' . $switches . ',d1', 'and keeps its place when there is no lane');
$b = harness_split_batches(harness_discover($public_root)['declared'], true);
$beside = array_filter($b['serial'], function (array $d): bool { return !harness_is_shell_gate($d) && harness_on_test_database($d); });
check(count($b['after_lane']) > 10 && !$beside, 'no suite of the estate is beside the lane on its database',
	count($b['after_lane']) . ' wait; beside it: ' . $names($beside));
$b = harness_split_batches(array($rec('a1', 'test-db', false, true), $rec('s1', 'safe')), true);
check(!$b['lane'] && $names($b['serial']) === 's1' && $names($b['alone']) === 'a1', 'a run whose only test-db suite runs alone starts no lane');
$b = harness_split_batches(array($rec('t1', 'test-db'), $rec('t2', 'test-db')), true);
check(!$b['lane'] && $names($b['serial']) === 't1,t2', 'a run of nothing but lane suites runs them here');
$b = harness_split_batches(array($rec('x', 'safe', true, true), $rec('y', 'db', true)), true);
check(count($b['refused']) === 2 && !$b['alone'] && !$b['pool'] && !$b['serial'], 'alone with parallel, and parallel outside the safe tier, are refused by name');
$gate = function (string $name, int $timeout = 180, array $needs = array()): array {
	return array('path' => $name . '.sh', 'meta' => array('name' => $name, 'tier' => 'safe', 'parallel' => true, 'alone' => false, 'timeout' => $timeout, 'needs' => $needs));
};
$b = harness_split_batches(array($gate('g1'), $rec('p1', 'safe', true), $gate('g2', 420), $gate('r1', 90, array('rust')), $rec('d1', 'db'), $gate('r2', 600, array('rust')), $gate('g3')), true);
check($names($b['pool']) === 'p1' && $names($b['serial']) === 'd1' && $names($b['gates']) === 'r2.sh,r1.sh,g2.sh,g1.sh,g3.sh',
	'pooled shell gates are a batch of their own: those that must follow one another first, then the longest', json_encode(array_map($names, $b)));
$b = harness_split_batches(array($gate('g1'), $rec('d1', 'db')), false);
check(!$b['gates'] && $names($b['serial']) === 'g1.sh,d1', 'and serial with --serial or --only');
$q = array($gate('r1', 90, array('rust')), $gate('r2', 90, array('rust')), $gate('g1'));
check(harness_next_gate($q, array()) === 0 && harness_next_gate($q, array($gate('r0', 90, array('rust')))) === 2
	&& harness_next_gate($q, array($gate('g0'))) === 0, 'one gate that builds with cargo at a time; the next free one goes ahead of it');
check(harness_next_gate(array($q[0]), array($gate('r0', 90, array('rust')))) === null && harness_next_gate(array(), array()) === null,
	'and none starts when each one left would have to wait');
$header = tempnam(sys_get_temp_dir(), 'hc-');
file_put_contents($header, "<?php\n/** @joinery-test\n * name: x\n * tier: test-db\n * alone: true\n * env: dev-only\n */\n");
$parsed = harness_parse_metadata($header);
check($parsed['alone'] === true && $parsed['env'] === 'dev-only', 'the header line is read, and the lines after it still are');
check(!isset($parsed['unknown']), 'a header the runner can read has no such line');
foreach (array('timout: 9', 'Timout: 9', 'time_out: 9', 'timeout = 9') as $line) {
	file_put_contents($header, "<?php\n/** @joinery-test\n * name: x\n * $line\n * alone: true\n * timeout: 600\n *\n * note: what it does.\n * tier: live\n */\n");
	$parsed = harness_parse_metadata($header);
	check($parsed['alone'] === true && $parsed['timeout'] === 600 && $parsed['unknown'] === array($line), "a line nobody can read is named, and the lines below it still count: $line", json_encode($parsed));
	check($parsed['tier'] === 'safe', 'and the text below the empty line is still no part of the header');
}
file_put_contents($header, "<?php\n/** @joinery-test\n * name: x\n * newer: true */\n/**\n * tier: live\n */\n");
$parsed = harness_parse_metadata($header);
check($parsed['tier'] === 'safe' && count($parsed['unknown']) === 1, 'nor is the comment after its own', json_encode($parsed));
file_put_contents($header, "<?php\n/** @joinery-test\n * name: x\n */\n/**\n * tier: live\n */\n");
check(harness_parse_metadata($header)['tier'] === 'safe', 'whatever the header\'s last line is');
file_put_contents($header, "#!/bin/bash\n# @joinery-test\n# name: x\n# newer: true\n# needs: [rust]\nset -u\n");
$parsed = harness_parse_metadata($header);
check($parsed['needs'] === array('rust') && $parsed['unknown'] === array('newer: true'), 'in a shell gate too, where the code under it is none', json_encode($parsed));
unlink($header);
check(empty($unread_lines), 'every line of every header here is one the runner reads', implode('; ', $unread_lines));

harness_finish();
?>
