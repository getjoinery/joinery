<?php
/** @joinery-test
 * name: changed_selection
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/tests/integration/site_run_spec_gate.sh, public_html/tests/integration/agent_job_marker_gate.sh]
 */
/**
 * The --changed selection logic, fed fabricated maps and change lists.
 *
 * The rule under guard: a scoped run may only ever run LESS than the full
 * gate, and only for a reason the map can state — never skip a suite it
 * cannot account for. So: an unknown suite runs; a change to how every suite
 * is started, or beside what, runs everything, and one to the harness runs
 * the PHP suites that ran what changed; a suite runs when a changed file is in its recorded reach, its
 * covers globs, its fixtures, or (for a dev-web suite) core; and a changed
 * code file nothing reaches is named, while prose is not. A PHP file whose
 * edit is only comments and layout runs the same code, so it selects nothing
 * through what loads it — but still where its text is the subject. An edit
 * inside function bodies selects, through what loads the file, only the
 * suites that ran one of those functions; any other kind of edit selects as
 * the whole file.
 *
 * Run: php tests/unit/changed_selection_test.php
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/discovery.php');
require_once(__DIR__ . '/../lib/coverage.php');
harness_boot();

$T = function ($path, $needs = array(), $covers = array()) {
	return array('path' => $path, 'meta' => array('needs' => $needs, 'covers' => $covers));
};
$mailbox = $T('public_html/plugins/mailbox/tests/drafts_test.php');
$vault   = $T('public_html/tests/vault/registry_test.php');
$web     = $T('public_html/tests/functional/api/member_screens_test.php', array('dev-web'));
$gate    = $T('public_html/tests/functional/sync/sync_sim_gate.sh', array('rust'), array('sync/**'));
$tests = array($mailbox, $vault, $web, $gate);
$map = array(
	'public_html/plugins/mailbox/tests/drafts_test.php' => array(
		'files' => array('public_html/plugins/mailbox/includes/Drafts.php'), 'covers' => array()),
	'public_html/tests/vault/registry_test.php' => array(
		'files' => array('public_html/includes/VaultCrypto.php'), 'covers' => array()),
	'public_html/tests/functional/api/member_screens_test.php' => array(
		'files' => array('public_html/tests/lib/http.php'), 'covers' => array()),
	'public_html/tests/functional/sync/sync_sim_gate.sh' => array('files' => array(), 'covers' => array()),
);

section('A change selects exactly what reaches it');

$r = coverage_select($tests, $map, array('public_html/plugins/mailbox/includes/Drafts.php'));
check(array_keys($r['selected']) === array('public_html/plugins/mailbox/tests/drafts_test.php'),
	'a mailbox file selects the suite that loads it, and nothing else', json_encode(array_keys($r['selected'])));
check($r['uncovered'] === array(), 'a reached file is not "uncovered"');

$r = coverage_select($tests, $map, array('public_html/includes/VaultCrypto.php'));
check(isset($r['selected']['public_html/tests/vault/registry_test.php']), 'a core file selects the suite that loads it');
check(isset($r['selected']['public_html/tests/functional/api/member_screens_test.php']),
	'and every dev-web suite — Apache-side reach is not in the include list');
check(!isset($r['selected']['public_html/plugins/mailbox/tests/drafts_test.php']),
	'but not a suite whose recorded reach misses it');

section('Unknown means run, never skip');

$r = coverage_select($tests, array(), array('public_html/docs/whatever.md'));
check(count($r['selected']) === count($tests),
	'with no map at all, everything runs — a missing map can only widen', count($r['selected']) . ' selected');

$r = coverage_select($tests, $map, array());
check($r['selected'] === array(), 'a clean tree selects nothing');

section('The overrides');

foreach (array('launch', 'function_trace', 'batches') as $f) {
	$r = coverage_select($tests, $map, array('public_html/tests/lib/' . $f . '.php'));
	check($r['run_all'] !== '', 'a change to how every suite is run runs the whole batch, with the reason stated (' . $f . '.php)', $r['run_all']);
}
$hp = 'public_html/tests/lib/harness.php';
$hmap = $map;
foreach ($hmap as $k => $e) {
	if (substr($k, -4) === '.php') $hmap[$k]['files'][] = $hp;
}
$hmap[$vault['path']]['functions'] = array('harness_boot' => true, 'harness_skip' => true);
$hmap[$mailbox['path']]['functions'] = array('harness_boot' => true);
$php_suites = array($mailbox['path'], $vault['path'], $web['path']);
$r = coverage_select($tests, $hmap, array($hp));
check($r['run_all'] === '' && array_keys($r['selected']) === $php_suites,
	'a harness edit outside its functions runs every PHP suite, and no shell gate: none loads it', json_encode($r));
$r = coverage_select($tests, $hmap, array($hp), array(), array($hp => array('harness_boot' => true)));
check(array_keys($r['selected']) === $php_suites, 'so does one inside a function they all ran', json_encode($r['selected']));
$r = coverage_select($tests, $hmap, array($hp), array(), array($hp => array('harness_skip' => true)));
check(array_keys($r['selected']) === array($vault['path'], $web['path']),
	'one inside a function few suites run selects those, and any suite whose functions are not known', json_encode($r['selected']));
$runner_test = $T('public_html/tests/unit/gate_lock_test.php', array(), array('public_html/tests/run.php'));
foreach (array('run.php', 'lib/coverage.php', 'lib/discovery.php', 'lib/gate.php') as $f) {
	$r = coverage_select(array_merge($tests, array($runner_test)), $map + array($runner_test['path'] => array('covers' => array(),
		'files' => array('public_html/tests/lib/coverage.php', 'public_html/tests/lib/discovery.php', 'public_html/tests/lib/gate.php'))), array('public_html/tests/' . $f));
	check($r['run_all'] === '' && array_keys($r['selected']) === array($runner_test['path']),
		'the rest of the runner selects the suites that load or cover it (' . $f . ')', json_encode($r));
}

$r = coverage_select($tests, $map, array('public_html/tests/lib/http.php'));
check($r['run_all'] === '' && array_keys($r['selected']) === array('public_html/tests/functional/api/member_screens_test.php'),
	'a helper library under tests/lib selects only the suites that load it, never the whole batch', json_encode(array_keys($r['selected'])));

$r = coverage_select($tests, $map, array('public_html/tests/vault/registry_test.php'));
check(isset($r['selected']['public_html/tests/vault/registry_test.php']), "a suite's own file selects it");

$r = coverage_select($tests, $map, array('public_html/tests/vault/fixtures/sealed.bin'));
check(isset($r['selected']['public_html/tests/vault/registry_test.php']), 'an area fixture selects its area');
check(!isset($r['selected']['public_html/plugins/mailbox/tests/drafts_test.php']), 'and only its area');

$r = coverage_select($tests, $map, array('public_html/tests/fixtures/shared.eml'));
check(count($r['selected']) === count($tests), 'the shared fixtures select everything when nothing says who reads them');
$r = coverage_select($tests, $map, array('public_html/tests/fixtures/shared.eml'), array(), array(), array($gate['path'] => true, 'public_html/tests/lib/http.php' => true));
check(array_keys($r['selected']) === array($web['path'], $gate['path']),
	'else the suites whose own text, or a test file they load, names a fixture', json_encode(array_keys($r['selected'])));
$readers = coverage_fixture_readers(dirname(__DIR__, 2));
check(isset($readers['public_html/tests/unit/changed_selection_test.php']) && !isset($readers[$hp]) && !isset($readers['public_html/tests/lib/http.php']),
	'read from the test code itself; the harness says the word and reads none', count($readers) . ' files');

check(coverage_fixtures_named('the fixtures of a suite, and FIXTURES') === array() && coverage_fixtures_named("'/fixtures/mail_' . \$x") === array('mail_')
	&& coverage_fixtures_named('"$HERE/fixtures/$name"') === true && coverage_fixtures_named("__DIR__ . '/fixtures'") === true && coverage_fixtures_named('F=$HERE/fixtures') === true,
	'a text names the fixtures it writes a path to, by the start of the name, or does not say which');
$named = array($own_area = 'public_html/tests/vault/registry_test.php' => array('sealed.'), $gate['path'] => array('sealed.bin'), $mailbox['path'] => true);
$pick = function (string $fixture) use ($tests, $map, $named) {
	return array_keys(coverage_select($tests, $map, array($fixture), array(), array(), $named)['selected']);
};
check($pick('public_html/tests/vault/fixtures/sealed.bin') === array($own_area, $gate['path']), 'a fixture selects the suites that name it, wherever they are', json_encode($pick('public_html/tests/vault/fixtures/sealed.bin')));
check($pick('public_html/tests/vault/fixtures/other.bin') === array(), 'and no suite of its area that names another');
check($pick('public_html/plugins/mailbox/tests/fixtures/any.eml') === array($mailbox['path']), 'one that does not say which it reads is selected by any fixture of its own area');

section('covers: globs — reach without loading');

check(coverage_glob_match('sync/**', 'sync/jd-core/src/reconcile.rs'), '** crosses directories');
check(coverage_glob_match('public_html/plugins/*/plugin.json', 'public_html/plugins/mailbox/plugin.json'),
	'* matches one segment');
check(!coverage_glob_match('public_html/plugins/*/plugin.json', 'public_html/plugins/mailbox/sub/plugin.json'),
	'and only one segment');
$r = coverage_select($tests, $map, array('sync/jd-core/src/order.rs'));
check(array_keys($r['selected']) === array('public_html/tests/functional/sync/sync_sim_gate.sh'),
	'a Rust change selects the Rust gate through covers:, and nothing else', json_encode(array_keys($r['selected'])));
$webby = $T('public_html/tests/functional/webby_test.php');
$r = coverage_select(array($webby), array($webby['path'] => array('files' => array('public_html/tests/lib/http.php'), 'covers' => array(), 'web' => true)), array('public_html/views/login.php'));
check(isset($r['selected'][$webby['path']]) && strpos($r['selected'][$webby['path']], 'drives the web server') === 0,
	'a suite whose last run drove the web server selects on a core change, though its header never said dev-web', json_encode($r['selected']));
$bare = $T('public_html/tests/integration/bare_gate.sh');
$r = coverage_select(array($bare), array($bare['path'] => array('files' => array(), 'covers' => array())), array('public_html/includes/Anything.php'));
check(isset($r['selected'][$bare['path']]) && strpos($r['selected'][$bare['path']], 'no covers') !== false,
	'a shell gate that declares no covers: is selected by any change: it never said what it tests', json_encode($r['selected']));

// This file's own folder holds the gate: its code is read where it stands.
$names = $T('public_html/tests/integration/site_run_spec_gate.sh', array(), array('maintenance_scripts/install_tools/_site_run_spec.sh'));
$sel_names = function ($file) use ($names) {
	return coverage_select(array($names), array($names['path'] => array('files' => array(), 'covers' => array())), array($file))['selected'][$names['path']] ?? '';
};
check($sel_names('maintenance_scripts/sysadmin_tools/recreate_site.sh') === 'names maintenance_scripts/sysadmin_tools/recreate_site.sh',
	'a shell gate is selected by a file its code names and its covers: does not');
check($sel_names('maintenance_scripts/sysadmin_tools/site_reads_of_nothing.sh') === '' && $sel_names('public_html/docs/installation.md') === ''
	&& $sel_names('public_html/VERSION') === '', 'and by no other, nor by the release number, of which it writes one of its own');

section('Uncovered names code, not prose');

$r = coverage_select($tests, $map, array(
	'public_html/assets/js/orphan.js', 'public_html/specs/some_spec.md', 'docs/notes.md',
));
check($r['uncovered'] === array('public_html/assets/js/orphan.js'),
	'an unreached code file is named; specs and markdown are not', json_encode($r['uncovered']));

section('A comment-only edit runs the same code');

$src = "<?php\n/** Doc. */\nfunction f(\$a) {\n\treturn \$a + 1; // one more\n}\n";
check(coverage_php_code_hash($src) === coverage_php_code_hash("<?php function f(\$a){return \$a+1;}"),
	'comments and layout do not change the code');
check(coverage_php_code_hash($src) !== coverage_php_code_hash("<?php function f(\$a){return \$a+2;}"),
	'a changed token does');
check(coverage_php_code_hash("<?php \$s = 'a  b';") !== coverage_php_code_hash("<?php \$s = 'a b';"),
	'whitespace inside a string is code');
check(coverage_php_code_hash("<?php \$s = <<<T\na  b\nT;\n") !== coverage_php_code_hash("<?php \$s = <<<T\na b\nT;\n"),
	'and so is whitespace inside a heredoc');
check(coverage_php_code_hash("<p>x</p>\n<?php echo 1; ?>\n<p>y</p>") !== coverage_php_code_hash("<p>x</p>\n<?php echo 1; ?>\n<p>y </p>"),
	'markup outside the tags is output');
check(coverage_php_code_hash('plain text') === null, 'a file that is not PHP has no code hash');
$cu = coverage_code_unchanged(array(
	'public_html/includes/A.php' => array("<?php // old\nx();", "<?php // new\nx();"),
	'public_html/includes/B.php' => array("<?php x();", "<?php y();"),
	'public_html/includes/C.php' => array(null, "<?php x();"),
	'public_html/assets/x.js'    => array("// old\nx();", "// new\nx();"),
));
check(array_keys($cu) === array('public_html/includes/A.php'),
	'only an existing PHP file whose change is prose counts; a new file or a non-PHP file never does', json_encode(array_keys($cu)));

$prose = array('public_html/includes/VaultCrypto.php' => true);
$r = coverage_select($tests, $map, array('public_html/includes/VaultCrypto.php'), $prose);
check($r['selected'] === array(), 'a comment-only core edit selects neither the suite that loads it nor a dev-web suite',
	json_encode(array_keys($r['selected'])));
check($r['uncovered'] === array(), 'and is not reported uncovered');
$r = coverage_select($tests, $map, array('public_html/tests/lib/launch.php'), array('public_html/tests/lib/launch.php' => true));
check($r['run_all'] === '' && !$r['selected'], 'a comment-only edit to how suites are run runs nothing', $r['run_all']);
$own = 'public_html/tests/vault/registry_test.php';
$r = coverage_select($tests, $map, array($own), array($own => true));
check(isset($r['selected'][$own]), "a suite's own file still selects it: its header is a comment");
$fx = 'public_html/tests/vault/fixtures/sample.php';
$r = coverage_select($tests, $map, array($fx), array($fx => true));
check(isset($r['selected'][$own]), 'a fixture still selects its area: its text is the data');
$gate_php = $T('public_html/tests/functional/sync/php_reader_gate.sh', array(), array('public_html/includes/Reader.php'));
$r = coverage_select(array($gate_php), array($gate_php['path'] => array('files' => array(), 'covers' => array())), array('public_html/includes/Reader.php'), array('public_html/includes/Reader.php' => true));
check(count($r['selected']) === 1 && strpos(reset($r['selected']), 'covers') === 0,
	'a covers: glob still selects: the suite declares it reads the text', json_encode($r['selected']));

$lock = "version = 4\n\n[[package]]\nname = \"ours\"\nversion = \"0.2.5\"\ndependencies = [\n \"serde\",\n]\n\n[[package]]\nname = \"serde\"\nversion = \"1.0.1\"\nsource = \"registry\"\n";
$locks = coverage_code_unchanged(array('sync/Cargo.lock' => array($lock, str_replace('0.2.5', '0.2.6', $lock)), 'other/Cargo.lock' => array($lock, str_replace('1.0.1', '1.0.2', $lock))));
check($locks === array('sync/Cargo.lock' => true), 'a Cargo.lock with another version of a crate of our own is the same code; with another dependency it is not', json_encode($locks));
$rust = $T('public_html/tests/functional/sync/rust_gate.sh', array(), array('sync/Cargo.lock'));
$sel_lock = function (array $same) use ($rust) {
	return count(coverage_select(array($rust), array($rust['path'] => array('files' => array(), 'covers' => array())), array('sync/Cargo.lock'), $same)['selected']);
};
check($sel_lock($locks) === 0 && $sel_lock(array()) === 1, 'and then it selects no suite that covers it');

section('An edit inside function bodies reaches only who ran them');

$base = <<<'PHP'
<?php
namespace App\Things;
use function App\helper;
interface Shape { public function area(): float; }
trait Named { public function label() { return 'n'; } }
class Box extends Base implements Shape {
	use Named;
	const SIDE = 2;
	protected $kind = 'box';
	public static function make($side = 2) { return new static(); }
	public function area(): float { $f = function ($x) { return $x * 2; }; return $f(self::SIDE); }
	public function size() { return 1; }
}
enum Suit: string { case Hearts = 'h'; public function color() { return 'red'; } }
function helper_two($a) { return $a + 1; }
$top = new class { public function run() { return 1; } };
PHP;
$edit = function ($from, $to) use ($base) {
	check(substr_count($base, $from) === 1, 'fixture edit applies: ' . $from);
	return coverage_function_change($base, str_replace($from, $to, $base));
};
check($edit('return 1; }' . "\n}", 'return 2; }' . "\n}") === array('box::size' => true), 'a method body edit names that method', json_encode($edit('return 1; }' . "\n}", 'return 2; }' . "\n}")));
check($edit('return $x * 2;', 'return $x * 3;') === array('box::area' => true), 'a closure inside a method belongs to the method');
check($edit("return 'n';", "return 'm';") === array('*::label' => true), "a trait's method matches by name (the trace reports it under the using class)");
check($edit("return 'red';", "return 'blue';") === array('suit::color' => true), 'an enum method body edit names it');
check($edit('return $a + 1;', 'return $a + 2;') === array('helper_two' => true), 'a global function body edit names it');
check($edit('return 1; } };', 'return 2; } };') === array('*::run' => true), 'an anonymous class method matches by name');
foreach (array(
	array('const SIDE = 2;', 'const SIDE = 3;', 'a constant'),
	array("protected \$kind = 'box';", "protected \$kind = 'crate';", 'a property default'),
	array('public static function make($side = 2)', 'public static function make($side = 3)', 'a default parameter'),
	array('public function size()', 'protected function size()', 'a visibility'),
	array('public function size() { return 1; }', 'public function size() { return 1; } public function extra() { return 0; }', 'an added method'),
	array("\tpublic function size() { return 1; }\n", '', 'a removed method'),
	array('function helper_two($a)', 'function helper_three($a)', 'a renamed global function'),
	array('use function App\\helper;', 'use function App\\other;', 'an imported name'),
	array('class Box extends Base', 'class Box extends Other', 'a class header'),
	array('public function area(): float; }', 'public function area(): int; }', 'an interface signature'),
	array("\$top = new class", "\$other = new class", 'top-level code'),
) as $c) {
	check($edit($c[0], $c[1]) === null, $c[2] . ' changing is a whole-file change');
}
check(coverage_function_change($base, null) === COVERAGE_SEEN_UNLOADED && coverage_function_change(null, $base) === COVERAGE_SEEN_UNLOADED, 'a file added or removed is a whole-file change, and one a page may see without loading it');
check(coverage_function_change($base, $base . "\nfunction (") === null, 'a file that does not parse is a whole-file change');
check(coverage_function_change($base, str_replace('return 1; }' . "\n}", "return 1; /* why */ }\n}", $base)) === array(),
	'a comment inside a body changes nothing');

check(coverage_function_key('App\\Things\\Box::Area') === 'box::area' && coverage_function_key('App\\helper_Two') === 'helper_two',
	'a traced name drops its namespace and case');
check(coverage_ran_any(array('box::size' => true), array('box::size' => true, 'x::y' => true)) === 'box::size', 'a suite that ran the method is hit');
check(coverage_ran_any(array('box::size' => true), array('box::area' => true)) === '', 'a suite that ran only others is not');
check(coverage_ran_any(array('*::label' => true), array('crate::label' => true)) === '*::label', 'a by-name key matches the method in any class');

$fn_map = array(
	'public_html/tests/vault/registry_test.php' => array('files' => array('public_html/includes/VaultCrypto.php'), 'covers' => array(),
		'functions' => array('vaultcrypto::seal' => true)),
	'public_html/plugins/mailbox/tests/drafts_test.php' => array('files' => array('public_html/includes/VaultCrypto.php'), 'covers' => array(),
		'functions' => array('vaultcrypto::open' => true)),
	'public_html/tests/functional/api/member_screens_test.php' => array('files' => array('public_html/includes/VaultCrypto.php'), 'covers' => array()),
	'public_html/tests/functional/sync/sync_sim_gate.sh' => array('files' => array(), 'covers' => array()),
);
$vc = 'public_html/includes/VaultCrypto.php';
$r = coverage_select(array($vault, $mailbox), $fn_map, array($vc), array(), array($vc => array('vaultcrypto::seal' => true)));
check(array_keys($r['selected']) === array('public_html/tests/vault/registry_test.php')
	&& strpos($r['selected']['public_html/tests/vault/registry_test.php'], 'runs vaultcrypto::seal') === 0,
	'a body edit selects the suite that ran it, naming the function, and spares the one that did not', json_encode($r['selected']));
check($r['uncovered'] === array(), 'a file reached but sparing every suite is still not "uncovered"');
$r = coverage_select(array($vault, $mailbox), $fn_map, array($vc), array(), array($vc => null));
check(count($r['selected']) === 2, 'a whole-file change selects every suite that loaded it');
$r = coverage_select(array($vault, $mailbox), $fn_map, array($vc));
check(count($r['selected']) === 2, 'no function answer for the file: file level');
$r = coverage_select(array($web), $fn_map, array($vc), array(), array($vc => array('vaultcrypto::seal' => true)));
check(isset($r['selected']['public_html/tests/functional/api/member_screens_test.php']),
	'a suite with no function set is file level (and a dev-web suite keeps its core rule)');
$r = coverage_select(array($vault), $fn_map, array('public_html/tests/vault/registry_test.php'), array(),
	array('public_html/tests/vault/registry_test.php' => array('x' => true)));
check(isset($r['selected']['public_html/tests/vault/registry_test.php']), "a suite's own file still selects it whatever changed inside");

section('A pass that checked nothing');
$pass_with = function (array $checks, array $stats) {
	return array('status' => 'pass', 'stats' => $stats + array('failed' => 0), 'sections' => $checks ? array(array('checks' => $checks)) : array());
};
$skip = array('label' => 'needs a superuser', 'passed' => null);
$guard = array('label' => HARNESS_REPO_UNCHANGED, 'passed' => true);
check(coverage_checked_nothing($pass_with(array($skip), array('total' => 0, 'passed' => 0, 'skipped' => 1)))
	&& coverage_checked_nothing($pass_with(array($skip, $guard), array('total' => 1, 'passed' => 1, 'skipped' => 1))), 'every check of its own skipped: named, whatever the harness added');
check(!coverage_checked_nothing($pass_with(array($skip, $skip, array('label' => 'a real one', 'passed' => true)), array('total' => 1, 'passed' => 1, 'skipped' => 2))), 'one real check beside more skips: not named');
check(!coverage_checked_nothing($pass_with(array($guard), array('total' => 1, 'passed' => 1, 'skipped' => 0)))
	&& !coverage_checked_nothing($pass_with(array(), array('total' => 9, 'passed' => 9, 'skipped' => 1))), 'nor one that skipped nothing, nor one whose checks were not kept');
check(strpos((string)file_get_contents(dirname(__DIR__) . '/lib/harness.php'), "'" . HARNESS_REPO_UNCHANGED . "'") !== false, 'the harness words its own check so');

section('What a run adds to the map');
$home = sys_get_temp_dir() . '/joinery-map-test-' . getmypid();
harness_defer(function () use ($home) { exec('rm -rf -- ' . escapeshellarg($home)); });
mkdir($home . '/cache', 0755, true);
mkdir($home . '/public_html/tests', 0755, true);
file_put_contents($home . '/public_html/tests/a_test.php', '<?php');
$r1 = $home . '/public_html';
$ran = function (array $names) use ($r1) { return coverage_fnset_put($r1, $names); };
$result = array('path' => 'tests/a_test.php', 'name' => 'a', 'status' => 'pass', 'stats' => array('total' => 5, 'skipped' => 0), 'web' => true,
	'files' => array('public_html/a.php', 'public_html/b.php'), 'functions_set' => $ran(array('A::one', 'B::two')));
$entry = function (array $r) use ($r1) { coverage_map_update(array($r), $r1); return coverage_map_load($r1)['public_html/tests/a_test.php']; };
$entry($result);
$thin = array('stats' => array('total' => 1, 'skipped' => 1), 'web' => false, 'files' => array('public_html/a.php', 'public_html/c.php'), 'functions_set' => $ran(array('A::one', 'C::three'))) + $result;
$e = $entry($thin);
check($e['files'] === array('public_html/a.php', 'public_html/b.php', 'public_html/c.php') && !empty($e['web'])
	&& array_keys((array)coverage_fnset_get($r1, $e['functions_set'])) === array('a::one', 'b::two', 'c::three'),
	'a run that skipped a check adds to the known reach and takes nothing away', json_encode($e));
$e = $entry(array('functions_set' => '') + $thin);
check(empty($e['functions_set']) && count($e['files']) === 3, 'with no trace of its own it leaves the suite at file level', json_encode($e));
$e = $entry($result);
check($e['files'] === $result['files'] && $e['functions_set'] === $result['functions_set'], 'a whole run says it all anew', json_encode($e));
$on_worker = array('worker_database' => true, 'stats' => array('total' => 4, 'skipped' => 0), 'files' => array('public_html/a.php')) + $result;
$e = $entry($on_worker);
check($e['files'] === $result['files'] && $e['site_checks'][0] === 5, 'a run on a worker database takes nothing away, and is not what the next is compared with', json_encode($e));
$map1 = coverage_map_load($r1);
check(coverage_checked_less(array($on_worker), $map1, $r1) === array('tests/a_test.php' => "4 checks; 5 on the site's database"), 'a pass there that checked less is named', json_encode(coverage_checked_less(array($on_worker), $map1, $r1)));
check(coverage_checked_less(array(array('stats' => $result['stats']) + $on_worker, array('status' => 'fail') + $on_worker, $result), $map1, $r1) === array(), 'one that checked as much is not, nor a fail, nor a run on the site\'s own');
$other = array('path' => 'tests/b_test.php') + $result;
$suite = array('path' => $r1 . '/tests/a_test.php', 'meta' => array());
$borrowed = array('reused_from' => array('run_id' => 'R')) + $on_worker;
$less = coverage_checked_less(array($borrowed, $other), $map1, $r1);
check(coverage_run_again($less, array($borrowed, $other), array($suite), $r1) === array(array($other), array($suite), array('tests/a_test.php' => 'R')),
	'a borrowed pass that turns out to have checked less is run again too, and no longer counted as borrowed', json_encode($less));
check(coverage_run_again($less, array($borrowed, $other), array(), $r1) === array(array($borrowed, $other), array(), array()),
	'no result is dropped without a suite to run in its place');
$e = $entry(array('stats' => array('total' => 3, 'skipped' => 0)) + $result);
check($e['site_checks'][0] === 5, 'the fullest pass of a test file is the one to compare with', json_encode($e['site_checks']));
file_put_contents($r1 . '/tests/a_test.php', '<?php // edited');
check(coverage_checked_less(array($on_worker), $map1, $r1) === array(), 'nor a test file edited since: its counts are of another test');

section('The agent, a repository of its own');
$r2 = $home . '/agent/public_html';
mkdir($r2 . '/tests', 0755, true);
mkdir($home . '/agent/cache');
file_put_contents($r2 . '/tests/says_gate.sh', 'cat "$JOINERY_AGENT_' . 'SOURCE/x.go"');
file_put_contents($r2 . '/tests/helper.php', "<?php getenv('JOINERY_AGENT_" . "SOURCE');");
foreach (array('loads', 'finds', 'plain') as $n) file_put_contents($r2 . "/tests/{$n}_test.php", '<?php');
$of = array('says_gate.sh' => array('files' => array()), 'loads_test.php' => array('files' => array('public_html/tests/helper.php')),
	'finds_test.php' => array('files' => array('public_html/a.php'), 'functions_set' => coverage_fnset_put($r2, array('AgentDistPublisher::' . 'sourcePath'))),
	'plain_test.php' => array('files' => array('public_html/a.php'), 'functions_set' => coverage_fnset_put($r2, array('AgentDistPublisher::findGo'))));
$run2 = function ($agent, array $more = array()) use ($r2, $of) {
	$results = array();
	foreach ($of as $n => $r) $results[] = $more + $r + array('path' => 'tests/' . $n, 'status' => 'pass');
	coverage_map_update($results, $r2, $agent);
	return coverage_map_load($r2);
};
$ask = function (array $map, $agent) use ($r2, $of) {
	$tests = array();
	foreach ($of as $n => $_) $tests[] = array('path' => 'public_html/tests/' . $n, 'meta' => array());
	return array_map('basename', array_keys(coverage_select_agent($tests, $map, $agent, $r2)));
};
$readers3 = array('says_gate.sh', 'loads_test.php', 'finds_test.php');
check($ask($run2(null), 'one') === $readers3, 'a suite reads it when its text says so, a test file it loads does, or it ran the code that finds it', json_encode($ask($run2(null), 'one')));
$m2 = $run2('one');
check($ask($m2, 'one') === array() && !isset($m2['public_html/tests/plain_test.php']['agent']), 'once they passed on this agent, nothing selects them', json_encode($m2));
check($ask($m2, 'two') === $readers3, 'another agent selects them all, and no other suite');
check($ask($m2, null) === $readers3, 'so does one that git cannot name');
check($ask($run2('two', array('status' => 'fail')), 'two') === $readers3, 'a fail on it does not count as having passed');
check($ask($run2('two', array('in_place' => true)), 'two') === $readers3, 'nor does a pass from the real tree, which may read another agent');
check($ask($run2('two'), 'two') === array(), 'and a pass on it settles them');
check($ask(array(), 'two') === array(), 'a suite never recorded is not its business: that one runs anyway');
$agent_readers = coverage_agent_readers(dirname(__DIR__, 2));
check(isset($agent_readers['public_html/tests/integration/agent_job_marker_gate.sh'], $agent_readers['public_html/plugins/server_manager/tests/agent_vocabulary_words_test.php'])
	&& !isset($agent_readers['public_html/tests/lib/private_copy.php']) && !isset($agent_readers[$hp]), 'read from the test code itself; the runner names it and reads none', count($agent_readers) . ' files');

section('Function sets');
$fs_root = sys_get_temp_dir() . '/fnset_test_' . getmypid() . '/public_html';
@mkdir(dirname($fs_root) . '/cache', 0777, true);
harness_defer(function () use ($fs_root) { shell_exec('rm -rf ' . escapeshellarg(dirname($fs_root))); });
$id1 = coverage_fnset_put($fs_root, array('App\\Box::Size', 'helper'));
$id2 = coverage_fnset_put($fs_root, array('helper', 'Box::size'));
check($id1 !== '' && $id1 === $id2, 'a set is stored by content: the same functions in any order and namespace give one id');
check(coverage_fnset_get($fs_root, $id1) === array('box::size' => true, 'helper' => true), 'and reads back as normalized keys');
check(coverage_fnset_get($fs_root, str_repeat('a', 40)) === null && coverage_fnset_get($fs_root, '../x') === null,
	'a missing or malformed id reads as nothing (file level), never as an empty set');
touch(coverage_fnset_dir($fs_root) . '/' . $id1 . '.json', time() - 100);
coverage_fnsets_prune($fs_root, 50);
check(!is_file(coverage_fnset_dir($fs_root) . '/' . $id1 . '.json'), 'an old set the map does not name is pruned');
$gone = coverage_fnset_put($fs_root, array('never_read'));
@unlink(coverage_fnset_dir($fs_root) . '/' . $gone . '.json');
$m = array('public_html/tests/x_test.php' => array('files' => array('public_html/includes/A.php'), 'functions_set' => $gone));
check(!isset(coverage_map_with_functions($m, array('public_html/includes/A.php' => array('a::b' => true)), $fs_root)['public_html/tests/x_test.php']['functions']),
	'a map entry whose set is gone stays file level');

section('The contract records reach');

// The map is only as honest as the contract underneath it: a suite's emitted
// JSON must carry the repo files its process loaded.
$out = (string)shell_exec(escapeshellarg(PHP_BINARY)
	. ' ' . escapeshellarg(dirname(__DIR__) . '/unit/box_variants_test.php') . ' --json 2>/dev/null');
$pos = strrpos($out, JOINERY_RESULT_SENTINEL);
$contract = $pos === false ? null : json_decode(trim(substr($out, $pos + strlen(JOINERY_RESULT_SENTINEL))), true);
check(is_array($contract) && !empty($contract['files']), 'a suite contract carries its loaded files');
check(is_array($contract) && !in_array(true, array_map(function ($f) {
	return strpos($f, 'vendor/') === 0 || strpos($f, '/') === 0;
}, $contract['files'] ?? array()), true), 'repo-relative, vendor excluded');
if (extension_loaded('xhprof')) {
	// With the trace prepended, as the runner does, the contract names the functions run.
	$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file='
		. escapeshellarg(dirname(__DIR__) . '/lib/function_trace.php') . ' '
		. escapeshellarg(dirname(__DIR__) . '/unit/box_variants_test.php') . ' --json 2>/dev/null');
	$pos = strrpos($out, JOINERY_RESULT_SENTINEL);
	$traced = $pos === false ? null : json_decode(trim(substr($out, $pos + strlen(JOINERY_RESULT_SENTINEL))), true);
	check(is_array($traced) && in_array('harness_boot', $traced['functions'] ?? array(), true),
		'a traced suite contract carries the functions it ran', is_array($traced) ? count($traced['functions'] ?? array()) . ' functions' : 'no contract');
	check(is_array($contract) && !isset($contract['functions']), 'an untraced one carries none');
} else {
	harness_skip('xhprof is not loaded here: no function trace to check');
}

harness_finish();
