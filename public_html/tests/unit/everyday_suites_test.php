<?php
/** @joinery-test
 * name: everyday_suites
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * Everyday and slow suites (tests/lib/everyday.php), fed fabricated suites,
 * times and changes.
 *
 *  - a slow suite runs in a scoped run only when the change is to its own file or
 *    to something its covers names directly, a file or one whole folder;
 *  - a suite is over its limit by its quickest pass, and a single pass on a busy
 *    machine is not enough to say so;
 *  - over the budget, a change may not add more test time than it takes out, and
 *    under it, or with too few suites timed, nothing is refused;
 *  - a suite's own time list starts afresh with another version of its file.
 *
 * Run: php tests/unit/everyday_suites_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/discovery.php');
require_once(__DIR__ . '/../lib/coverage.php');
harness_boot();

$root = '/site/public_html';
$suite = function (string $rel, array $meta = array()) use ($root) {
	return array('path' => $root . '/' . $rel, 'meta' => $meta + array('name' => basename($rel), 'tier' => 'safe', 'env' => 'any', 'covers' => array(), 'slow' => false));
};
$entry = function (float ...$seconds) { return array('times' => array('v', array_map(function ($s) { return (int)round($s * 1000); }, $seconds))); };
$names = function (array $records) { return implode(',', array_map(function ($d) { return $d['meta']['name']; }, $records)); };

section('Which slow suites a change runs');
foreach (array('sync/**' => true, 'public_html/adm/**' => true, 'maintenance_scripts/install_tools/install.sh' => true, 'maintenance_scripts/install_tools/joinery_unseal/**' => true,
		'public_html/includes/Sandbox*.php' => true, 'public_html/plugins/**Sandbox*.php' => false, 'public_html/includes/a*.php' => false,
		'public_html/**' => false, 'maintenance_scripts/**' => false, 'public_html/plugins/**' => false, 'public_html/views/*.php' => false, 'public_html/plugins/**admin/**' => false,
		'public_html/**.php' => false, 'maintenance_scripts/install_tools/*.sh' => false) as $glob => $direct) {
	check(everyday_names_directly($glob) === $direct, $glob . ($direct ? ' names its subject' : ' does not'));
}
$quick = $suite('tests/a/quick_test.php');
$slow = $suite('tests/a/slow_gate.sh', array('slow' => true, 'covers' => array('maintenance_scripts/x.sh', 'maintenance_scripts/lib/*.sh')));
$split = function (array $changed, array $same = array()) use ($quick, $slow, $root, $names) {
	list($run, $left) = everyday_split(array($quick, $slow), $changed, $same, $root);
	return $names($run) . '|' . $names($left);
};
check($split(array('public_html/includes/A.php')) === 'quick_test.php|slow_gate.sh', 'an everyday suite runs, a slow one the change does not name is left');
check($split(array('maintenance_scripts/lib/y.sh')) === 'quick_test.php|slow_gate.sh', 'nor does a pattern in its covers name it');
check($split(array('maintenance_scripts/x.sh')) === 'quick_test.php,slow_gate.sh|', 'the script its covers names runs it');
check($split(array('public_html/tests/a/slow_gate.sh')) === 'quick_test.php,slow_gate.sh|', 'and so does its own file');
check($split(array('maintenance_scripts/x.sh'), array('maintenance_scripts/x.sh' => true)) === 'quick_test.php|slow_gate.sh', 'a change to comments alone does not');

section('What a suite takes');
$times = null;
foreach (array(1, 2, 3, 4, 5, 6) as $ms) $times = everyday_times_add($times, 'v1', $ms);
check($times === array('v1', array(2, 3, 4, 5, 6)), 'the last five passes are kept', json_encode($times));
check(everyday_times_add($times, 'v2', 9) === array('v2', array(9)), 'another version of the test starts its own list');
check(everyday_times_add('junk', 'v1', 9) === array('v1', array(9)) && everyday_time(array()) === null && everyday_time(null) === null, 'an entry without times has none');
$t = everyday_time($entry(9, 30, 12));
check($t === array('quickest' => 9.0, 'passes' => 3), 'the quickest of them is its time', json_encode($t));
check(everyday_is_over(everyday_time($entry(11, 12, 40))) && !everyday_is_over(everyday_time($entry(9, 40, 40))), 'over the limit is said of the quickest pass');
check(!everyday_is_over(everyday_time($entry(15))) && everyday_is_over(everyday_time($entry(21))), 'and of a single pass only from twice the limit');

section('Where the estate stands');
$estate = array($quick, $slow, $suite('tests/a/long_test.php'), $suite('tests/a/was_slow_test.php', array('slow' => true)),
	$suite('tests/a/live_test.php', array('tier' => 'live')), $suite('tests/a/prod_test.php', array('tier' => 'db', 'env' => 'prod-verify')));
$map = array('public_html/tests/a/quick_test.php' => $entry(6, 6, 6), 'public_html/tests/a/slow_gate.sh' => $entry(120, 120, 120), 'public_html/tests/a/long_test.php' => $entry(30, 24, 36),
	'public_html/tests/a/was_slow_test.php' => $entry(1, 1, 1), 'public_html/tests/a/live_test.php' => $entry(600), 'public_html/tests/a/prod_test.php' => $entry(600));
$s = everyday_state($estate, $map, $root);
check($s['suites'] === 2 && abs($s['minutes'] - 0.5) < 0.001 && $s['known'], 'the everyday total is the everyday suites\', no live or production one\'s', json_encode($s));
check(everyday_state($estate, array('public_html/tests/a/quick_test.php' => $entry(6, 25, 25, 25, 25)) + $map, $root)['minutes'] === $s['minutes'], 'and passes on a busy machine do not move it');
check($s['slow_suites'] === 2 && abs($s['slow_minutes'] - 121 / 60) < 0.001, 'the slow ones are added up apart');
check($s['over'] === array('tests/a/long_test.php' => 24.0) && $s['quick'] === array('tests/a/was_slow_test.php' => 1.0), 'one over the limit is named, and one marked slow that is quick');
$s2 = everyday_state($estate, array('public_html/tests/a/long_test.php' => $entry(14)) + $map, $root);
check($s2['over'] === array() && $s2['once'] === array('tests/a/long_test.php' => 14.0), 'one that was over it once is kept apart');
$s2 = everyday_state($estate, array(), $root);
check(!$s2['known'] && $s2['untimed'] === 2 && strpos(everyday_summary($s2), 'not timed') !== false, 'with no times the total is not judged, and the line says so');
check(everyday_state(array($suite(array_key_first(EVERYDAY_LONG))), array('public_html/' . array_key_first(EVERYDAY_LONG) => $entry(40, 40, 40)), $root)['over'] === array(), 'one allowed to take longer is not named');
foreach (EVERYDAY_SET_ASIDE as $begins => $why) {
	$some = array_map(function ($f) { return substr($f, strlen(dirname(__DIR__, 2)) + 1); }, glob(dirname(__DIR__, 2) . '/' . $begins . '*_test.php') ?: array());
	$one = $suite($some[0] ?? 'none', array('slow' => true));
	check($some && $why !== '' && everyday_state(array($one), array('public_html/' . ($some[0] ?? 'none') => $entry(1, 1, 1)), $root)['quick'] === array(), $begins . ' is there, says why, and is not called quick enough to be everyday');
}
foreach (EVERYDAY_LONG as $rel => $why) check(is_file(dirname(__DIR__, 2) . '/' . $rel) && $why !== '', $rel . ' is there and says why');

section('What a change may not do');
$state = array('minutes' => 31.0, 'known' => true, 'over' => array('tests/a/long_test.php' => 24.0));
$under = array('minutes' => 29.0) + $state;
$none = array('in' => array(), 'out' => array());
$no = everyday_refusals(array('public_html/tests/a/long_test.php'), $under, $none);
check(count($no) === 1 && strpos($no[0], 'tests/a/long_test.php takes 24 s') === 0, 'leave its own suite over the limit', json_encode($no));
check(everyday_refusals(array('public_html/includes/A.php'), $under, $none) === array(), 'another\'s is not held against it');
$in = array('in' => array('tests/a/new_test.php' => 3.0), 'out' => array());
$no = everyday_refusals(array(), $state, $in);
check(count($no) === 1 && strpos($no[0], 'tests/a/new_test.php (3.0 s)') !== false, 'over the budget, bring in a test and take none out', json_encode($no));
check(everyday_refusals(array(), $under, $in) === array(), 'under it, a test comes in freely');
check(everyday_refusals(array(), $state, array('out' => array('tests/a/old_test.php' => 3.5)) + $in) === array(), 'over it, as much out as in is enough');
check(everyday_refusals(array(), array('known' => false) + $state, $in) === array(), 'and with too few suites timed nothing is judged');

$before = function ($path) use ($quick) {
	return array('public_html/tests/a/gone_test.php' => $quick['meta'], 'public_html/tests/a/slow_gate.sh' => $quick['meta'], 'public_html/tests/a/quick_test.php' => $quick['meta'])[$path] ?? null;
};
$moved = everyday_moved(array('public_html/tests/a/gone_test.php', 'public_html/tests/a/slow_gate.sh', 'public_html/tests/a/quick_test.php', 'public_html/tests/a/long_test.php', 'public_html/includes/A_test.php', 'public_html/tests/lib/http.php'),
	$estate, $map + array('public_html/tests/a/gone_test.php' => $entry(4)), $root, $before);
check($moved === array('in' => array('tests/a/long_test.php' => 24.0), 'out' => array('tests/a/gone_test.php' => 4.0, 'tests/a/slow_gate.sh' => 120.0)),
	'a new suite comes in; a removed one and one now slow go out; a suite that stays, and a file that is no suite, are neither', json_encode($moved));

$named = function ($name) use ($quick) { return array('name' => $name) + $quick['meta']; };
$renamed = everyday_moved(array('public_html/tests/a/was_test.php', 'public_html/tests/a/is_test.php'),
	array(array('path' => $root . '/tests/a/is_test.php', 'meta' => $named('same'))), array('public_html/tests/a/was_test.php' => $entry(3), 'public_html/tests/a/is_test.php' => $entry(4)), $root,
	function ($path) use ($named) { return $path === 'public_html/tests/a/was_test.php' ? $named('same') : null; });
check($renamed === array('in' => array(), 'out' => array()), 'a suite whose file got another name is neither, whatever its two times are', json_encode($renamed));

section('A time that is taken again');
$t = array('public_html/tests/a/quick_test.php');
check(everyday_time_again('tests/a/quick_test.php', $quick['meta'], $t, 21000), 'a pass over the limit of a suite the change touched is not borrowed');
check(!everyday_time_again('tests/a/quick_test.php', $quick['meta'], $t, 9000) && !everyday_time_again('tests/a/quick_test.php', $quick['meta'], array(), 21000)
	&& !everyday_time_again('tests/a/quick_test.php', array('slow' => true) + $quick['meta'], $t, 21000), 'one under it, one the change leaves alone and a slow suite are');

section('What only slow suites reach');
$rec = function ($name, array $covers, $slow = false) use ($quick, $root) { return array('path' => $root . '/tests/a/' . $name, 'meta' => array('slow' => $slow, 'covers' => $covers) + $quick['meta']); };
$recs = array($rec('s_gate.sh', array('x/*.sh'), true), $rec('e_gate.sh', array('x/a.sh')));
$files = array('x/a.sh', 'x/b.sh', 'x/none.txt', 'x/b.md');
check(everyday_only_slow($recs, $files, array(), array(), $root) === array('x/b.sh'), 'a file is named when the slow suite that tests it is left out, not when an everyday one tests it too or none does');
check(everyday_only_slow($recs, array('x/b.sh', 'public_html/tests/a/s_gate.sh'), array(), array(), $root) === array() && everyday_only_slow($recs, $files, array('x/b.sh' => true), array(), $root) === array(),
	'and not when that suite runs, nor for a change of comments alone');
$page = 'public_html/plugins/q/views/x.php';
$walk = array($rec('walk_test.php', array('public_html/plugins/**views/*.php'), true), $rec('scan_test.php', array('public_html/**.php')));
$loads = array('public_html/tests/a/walk_test.php' => array('files' => array($page)), 'public_html/tests/a/scan_test.php' => array('files' => array(), 'covers' => array('public_html/**')));
check(everyday_only_slow($walk, array($page), array(), $loads, $root) === array($page), 'a page only a slow suite opens is named, though an everyday one scanned its text');
check(everyday_scans('public_html/**.php') && everyday_scans('public_html/plugins/**views/*.php') && !everyday_scans('public_html/plugins/q/**') && !everyday_scans('public_html/includes/A.php'),
	'a pattern over all the code is a scan; one over a plugin of its own, and a file, are not');

section('A pass that skipped what it once checked');
$self = 'tests/unit/everyday_suites_test.php';
$pass = function ($total, $skipped) use ($self) { return array(array('path' => $self, 'status' => 'pass', 'stats' => array('total' => $total, 'skipped' => $skipped))); };
$full = array('public_html/' . $self => array('site_checks' => array(39, 0, md5_file(PathHelper::getIncludePath($self)))));
$here = rtrim(PathHelper::getIncludePath(''), '/');
check(coverage_skipped_more($pass(19, 1), $full, $here) === array($self => '19 checks, 1 skipped; 39 at its fullest'), 'is said, with both counts');
check(coverage_skipped_more($pass(38, 0), $full, $here) === array() && coverage_skipped_more($pass(19, 1), array('public_html/' . $self => array('site_checks' => array(39, 0, 'another'))), $here) === array(),
	'a check fewer with none skipped is not, nor is another version of the test');

section('The header');
$meta = harness_parse_metadata('x_test.php', "<?php\n/** @joinery-test\n * name: x\n * tier: db\n * slow: true\n * env: any\n */\n");
check($meta['slow'] === true && $meta['env'] === 'any' && $meta['name'] === 'x' && !everyday_counts($meta), 'slow: true is read, and the lines after it');
check(harness_parse_metadata('x_test.php', "<?php\n/** @joinery-test\n * tier: db\n */\n")['slow'] === false && harness_parse_metadata('x_test.php', "<?php\n") === null, 'without it a suite is an everyday one');

section('The last run of everything');
$dir = harness_scratch_dir('everyday');
check(everyday_last_full($dir) === null, 'none yet');
everyday_last_full_write($dir, array('run_id' => 'r', 'started' => '2026-01-02T03:04:05Z', 'commit' => 'abc', 'tests' => 2, 'failed' => array('tests/a/x_test.php' => 'x')));
check(everyday_last_full($dir)['failed'] === array('tests/a/x_test.php' => 'x') && count(glob($dir . '/*')) === 1, 'what it found is read back, and nothing else is left behind');

harness_finish();
