<?php
/** @joinery-test
 * name: undefined_variables
 * tier: safe
 * env: dev-only
 * needs: [psalm]
 * timeout: 1200
 * alone: true
 * covers: [public_html/**.php, maintenance_scripts/**.php]
 */
/**
 * No edited PHP file reads a variable on a path where it may never have been
 * set.
 *
 * Checks the PHP files git status lists as edited or new (what --changed runs
 * on), with Psalm, through tests/lib/undefined_variables.php: see there for
 * what is reported and why. Every finding fails. A run with nothing edited
 * checks nothing and passes.
 *
 * The covers glob is every PHP file, so any PHP edit runs this suite and no
 * earlier pass of it is reused for a tree whose PHP differs.
 *
 * It runs alone: over a hundred edited files Psalm holds about 3 GB, which beside
 * other suites can use up the machine's memory. Each Psalm run has a memory limit
 * too (UNDEFVAR_MEMORY_LIMIT): one that goes over is killed and fails this suite.
 *
 * Run: php tests/run.php --changed (or --filter=undefined_variables)
 *
 * @version 1.4 - each Psalm run has a memory limit, proven here with a small one
 * @version 1.3 - it runs alone, for the memory Psalm takes
 * @version 1.2 - a long list is checked in groups (UNDEFVAR_FILES_AT_ONCE), each with the planted reads in it
 * @version 1.1 - a class-folder file is checked as itself (the row for undefvar_held_twice, and the planted class below)
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/coverage.php');
require_once(__DIR__ . '/../lib/undefined_variables.php');
harness_boot();

$repo_root = dirname(PathHelper::getSiteRoot() . '/public_html', 1);

section('The detector itself');

// A read of a variable set in only one branch, and an include the detector
// must not let hide it. Checked in memory, so a broken stripper fails here
// rather than passing every file.
$stripped = undefvar_strip_dynamic_includes("<?php\nrequire_once(PathHelper::getIncludePath(\n'x.php'));\nrequire_once('/abs/y.php');\n\$a = 1;\n");
check(substr_count($stripped, "\n") === 5, 'a stripped include keeps every line where it was', json_encode($stripped));
check(strpos($stripped, 'PathHelper') === false && strpos($stripped, "require_once('/abs/y.php')") !== false,
	'only an include Psalm cannot resolve is stripped', json_encode($stripped));
check(undefvar_files_to_check(array('public_html/tests/unit/x_test.php', 'public_html/vendor/a/b.php', 'README.md',
		'public_html/specs/a.php', 'public_html/no_such_file.php'), $repo_root) === array(),
	'test files, vendored code, specs, non-PHP and deleted files are not checked');

// A checked file that lives in a class folder must be left out of that folder,
// or Psalm keeps the original's class and checks none of the copy.
$web_root = $repo_root . '/public_html';
check(undefvar_held_twice(array(realpath($web_root . '/includes/PathHelper.php'), realpath($web_root . '/serve.php')),
		array($web_root . '/includes', $web_root . '/data')) === array(realpath($web_root . '/includes/PathHelper.php')),
	'a checked file inside a class folder is named to be left out of it, and one outside is not');

// The memory limit Psalm runs under, proven on a program that takes 200 MB when
// allowed 64: it must be killed, never finish.
$cap = undefvar_memory_cap('64M');
if ($cap === '') {
	harness_skip('a run that goes over its memory limit is killed', 'this user has no systemd user manager, so Psalm runs unlimited');
} else {
	$said = array();
	exec($cap . escapeshellarg(PHP_BINARY) . ' -d memory_limit=-1 -r '
		. escapeshellarg('$a = array(); for ($i = 0; $i < 200; $i++) { $a[] = str_repeat("x", 1048576); } echo "finished";')
		. ' 2>/dev/null; exit $?', $said, $rc);
	check($rc === 137 && !$said, 'a run that goes over its memory limit is killed', 'exit ' . $rc . ' ' . implode(' ', $said));
}

// Psalm's cache lives with whoever runs it: it touches its own cache files,
// which a shared directory under the site's cache/ (the web user's) refuses.
// Psalm drops its cache when its config changes, so the config is written to
// the same place every run, which one run at a time holds.
$cache = undefvar_cache_dir();
$work = $cache . '/work';
$work_lock = fopen($cache . '/work.lock', 'c');
if ($work_lock === false || !flock($work_lock, LOCK_EX)) {
	check(false, 'the work directory can be held', $cache);
	harness_finish();
}
harness_defer(function () use ($work_lock) { flock($work_lock, LOCK_UN); fclose($work_lock); });

// The probe: a function that reads a variable one branch never sets, checked
// in the same Psalm run as the edited files. It must be found, or a clean
// result for them means nothing.
@mkdir($work, 0770, true);
$probe_label = 'probe (a planted read of a variable one branch never sets)';
file_put_contents($work . '/probe.php', "<?php\nfunction undefvar_probe(\$x) {\n"
	. "\trequire_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));\n"
	. "\tif (\$x) { \$a = 1; } else { \$b = 2; }\n\treturn \$a;\n}\n");

$changed = coverage_changed_files($repo_root);
$files = $changed === null ? array() : undefvar_files_to_check($changed, $repo_root);
$planted = array($probe_label => $work . '/probe.php');

// The class probe: the same planted read inside a copy of a class that lives
// in a class folder, checked as an edited file of that folder is. Psalm then
// meets the class twice unless the original is left out, and a check that
// kept the original would report nothing here. A class no edit is in.
$class_label = 'class probe (the planted read inside a class of includes/)';
$class_line = 0;
$stands_for = array();
foreach (array('includes/SqlCondition.php', 'includes/LogicResult.php', 'includes/PathHelper.php', 'includes/IpAddress.php') as $candidate) {
	if (in_array('public_html/' . $candidate, $files, true) || !is_file($web_root . '/' . $candidate)) { continue; }
	$lines = explode("\n", (string)file_get_contents($web_root . '/' . $candidate));
	foreach ($lines as $i => $line) {
		if (preg_match('/^(final\s+|abstract\s+)?class\s+\w+[^{]*\{\s*$/', $line)) {
			array_splice($lines, $i + 1, 0, array('	public static function undefvar_class_probe($x) {', '		if ($x) { $a = 1; } else { $b = 2; }', '		return $a;', '	}'));
			$class_line = $i + 4;
			break;
		}
	}
	if ($class_line > 0) {
		file_put_contents($work . '/class_probe.php', implode("\n", $lines));
		$planted[$class_label] = $work . '/class_probe.php';
		$stands_for[$class_label] = $web_root . '/' . $candidate;
		break;
	}
}
check($class_line > 0, 'a class of includes/ that no edit is in was found to plant the class probe in');

$by_file = array();
$groups = array_chunk($files, UNDEFVAR_FILES_AT_ONCE) ?: array(array());
foreach ($groups as $i => $group) {
	$sources = $planted;
	foreach ($group as $rel) { $sources[$rel] = $repo_root . '/' . $rel; }
	try {
		$findings = undefvar_check($sources, $repo_root, $work, $cache, $stands_for);
	} catch (Throwable $e) {
		check(false, 'Psalm runs', $e->getMessage());
		$by_file = null;
		break;
	}
	$found = array();
	foreach ($findings as $f) { $found[$f['file']][] = $f; }
	// The planted reads are asked of every group: one that misses them checked nothing.
	$of = count($groups) > 1 ? ' (group ' . ($i + 1) . ' of ' . count($groups) . ')' : '';
	$probe = $found[$probe_label] ?? array();
	check(count($probe) === 1 && $probe[0]['line'] === 5 && $probe[0]['type'] === 'PossiblyUndefinedVariable',
		'a variable set in one branch only is found, past an include Psalm cannot resolve' . $of, json_encode($probe));

	$class_probe = $found[$class_label] ?? array();
	check(count($class_probe) === 1 && $class_probe[0]['line'] === $class_line && $class_probe[0]['type'] === 'PossiblyUndefinedVariable',
		'the same read planted in a class that lives in a class folder is found' . $of, json_encode($class_probe));
	unset($found[$probe_label], $found[$class_label]);
	$by_file += $found;
}

if ($by_file !== null) {
	section('The edited PHP files');
	if ($changed === null) {
		check(false, 'git status answers here');
	} elseif (!$files) {
		check(true, 'no PHP file is edited, so there is nothing to check');
	} else {
		foreach ($files as $rel) {
			foreach ($by_file[$rel] ?? array() as $f) {
				check(false, $f['file'] . ':' . $f['line'] . ' ' . $f['message'], $f['type']);
			}
		}
		check(true, count($files) . ' edited PHP file(s) checked');
	}
}

harness_finish();
