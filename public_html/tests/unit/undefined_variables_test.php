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
 * It runs alone: over a full group of files Psalm holds more than 1 GB, which
 * beside other suites can use up the machine's memory. Each Psalm run has a memory limit
 * too (UNDEFVAR_MEMORY_LIMIT): one that goes over is killed and fails this suite.
 *
 * Run: php tests/run.php --changed (or --filter=undefined_variables)
 *
 * @version 1.6 - a planted page that reads a name nothing sets is found, and the names a page is given are not
 * @version 1.5 - a planted trait and a class of a name used twice are found; a planted class answers otherwise on every run, so a run that went by what Psalm remembered fails
 * @version 1.4 - each Psalm run has a memory limit, proven here with a small one
 * @version 1.3 - it runs alone, for the memory Psalm takes
 * @version 1.2 - a long list is checked in groups (UNDEFVAR_FILES_AT_ONCE), each with the planted reads in it
 * @version 1.1 - a class-folder file is checked as itself (the planted class below)
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/coverage.php');
require_once(__DIR__ . '/../lib/undefined_variables.php');
harness_boot();

$repo_root = dirname(PathHelper::getSiteRoot() . '/public_html', 1);
$web_root = $repo_root . '/public_html';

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

check(undefvar_classes_in("<?php\n#[Attribute] final class One {}\n\tabstract class Two {}\nenum Three: int {}\n// class Four\ntrait Five {}\n")
		=== array('one', 'two', 'three', 'five'),
	'every way a class, trait or enum is begun is known, and a comment is not one');
$ends = array();
foreach (array("trait T {}\n", "trait T {}\n?>", "trait T {}\n?>\n<p>after</p>\n", "trait T {}\n// the end") as $end) {
	foreach (token_get_all(undefvar_use_traits("<?php\n" . $end)) as $tok) {
		if (is_array($tok) && $tok[0] === T_STRING && $tok[1] === 'UndefvarUses_T') { $ends[] = $end; }
	}
}
check(count($ends) === 4, 'a trait gets a class that uses it, however its file ends', json_encode($ends));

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
// The copy of the code it reads is at the same place every run, whichever tree
// is tested, and one run at a time holds it.
$kept = undefvar_cache_dir();
$cache = $kept . '/psalm';
$work = $kept . '/work';
$work_lock = fopen($kept . '/work.lock', 'c');
if ($work_lock === false || !flock($work_lock, LOCK_EX)) {
	check(false, 'the work directory can be held', $kept);
	harness_finish();
}
harness_defer(function () use ($work_lock) { flock($work_lock, LOCK_UN); fclose($work_lock); });

// The probe: a function that reads a variable one branch never sets, checked
// in the same Psalm run as the edited files. It must be found, or a clean
// result for them means nothing.
@mkdir($work, 0770, true);
$probe = 'public_html/undefvar_probe.php';
file_put_contents($work . '/probe.php', "<?php\nfunction undefvar_probe(\$x) {\n"
	. "\trequire_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));\n"
	. "\tif (\$x) { \$a = 1; } else { \$b = 2; }\n\treturn \$a;\n}\n");

$changed = coverage_changed_files($repo_root);
$files = $changed === null ? array() : undefvar_files_to_check($changed, $repo_root);
$planted = array($probe => $work . '/probe.php');

// The class probe: the same planted read inside a class that lives in a class
// folder, checked as an edited file of that folder is. Psalm must read the
// class with the planted read in it; one that also met the folder's own would
// report nothing here, and it is made easy to meet: UndefvarStop, below, loads
// it by path. A class no edit is in.
$class_probe = '';
$class_line = 0;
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
		$class_probe = 'public_html/' . $candidate;
		$planted[$class_probe] = $work . '/class_probe.php';
		break;
	}
}
check($class_line > 0, 'a class of includes/ that no edit is in was found to plant the class probe in');

// The memory probe: Psalm keeps what it learned of each file from run to run,
// and what it reports of one file can hang on another. This one never changes,
// and reads a variable that is unset only if UndefvarStop::stop() returns. The
// class is in a class folder and not checked, as a class someone else edits is,
// and says the other thing each time. Went Psalm by what it remembered, it
// would report the read when it is safe, or miss it when it is not.
$memory_probe = 'public_html/undefvar_memory_probe.php';
file_put_contents($work . '/memory_probe.php', "<?php\nfunction undefvar_memory_probe(\$x) {\n"
	. "\tif (\$x) { \$a = 1; } else { UndefvarStop::stop(); }\n\treturn \$a;\n}\n");
$planted[$memory_probe] = $work . '/memory_probe.php';
$stop = $work . '/stop.php';
$around = array('public_html/includes/UndefvarStop.php' => $stop);

// The twin probe: the planted read in a second class of a name that a class
// folder has too, as every theme's PublicPage is. Psalm checks nothing inside
// the second class of a name.
$twin_probe = 'public_html/theme/undefvar_twin_probe.php';
file_put_contents($work . '/twin_probe.php', "<?php\nclass UndefvarStop {\n\tpublic static function twin(\$x) {\n"
	. "\t\tif (\$x) { \$a = 1; } else { \$b = 2; }\n\t\treturn \$a;\n\t}\n}\n");
$planted[$twin_probe] = $work . '/twin_probe.php';

// The trait probe: the planted read in a trait nothing uses, past a call of a
// method only the class using it would have, and of one only its parent would.
$trait_probe = 'public_html/undefvar_trait_probe.php';
file_put_contents($work . '/trait_probe.php', "<?php\ntrait UndefvarTrait {\n\tpublic function plant(\$x) {\n\t\t\$this->of_the_class(self::OF_THE_CLASS); parent::of_its_parent(\$x);\n"
	. "\t\tif (\$x) { \$a = 1; } else { \$b = 2; }\n\t\treturn \$a;\n\t}\n}\n");
$planted[$trait_probe] = $work . '/trait_probe.php';

// The page probe: code outside any function, which reads a name every page is given,
// then one nothing sets. The same text in an includes/ folder is part of a page.
$page_probe = 'public_html/views/undefvar_page_probe.php';
$part_probe = 'public_html/includes/setup_steps/undefvar_part_probe.php';
file_put_contents($work . '/page_probe.php', "<?php\necho \$is_valid_page;\necho \$undefvar_nobody_sets;\n");
$planted[$page_probe] = $planted[$part_probe] = $work . '/page_probe.php';

$by_file = array();
$groups = array_chunk($files, UNDEFVAR_FILES_AT_ONCE) ?: array(array());
foreach ($groups as $i => $group) {
	$sources = $planted;
	foreach ($group as $rel) { $sources[$rel] = $repo_root . '/' . $rel; }
	$returns = strpos((string)@file_get_contents($stop), ': never') !== false; // the other of what it said last time
	file_put_contents($stop, "<?php\nrequire_once(__DIR__ . '/" . basename($class_probe) . "');\n"
		. "class UndefvarStop {\n\tpublic static function stop(): "
		. ($returns ? 'void { echo 1; }' : 'never { exit(1); }') . "\n}\n");
	try {
		$findings = undefvar_check($sources, $repo_root, $work, $cache, $around);
	} catch (Throwable $e) {
		check(false, 'Psalm runs', $e->getMessage());
		$by_file = null;
		break;
	}
	$found = array();
	foreach ($findings as $f) { $found[$f['file']][] = $f; }
	// The planted reads are asked of every group: one that misses them checked nothing.
	$of = count($groups) > 1 ? ' (group ' . ($i + 1) . ' of ' . count($groups) . ')' : '';
	$is_at = function ($rel, $line) use ($found) {
		$f = $found[$rel] ?? array();
		return count($f) === 1 && $f[0]['line'] === $line && $f[0]['type'] === 'PossiblyUndefinedVariable';
	};
	check($is_at($probe, 5), 'a variable set in one branch only is found, past an include Psalm cannot resolve' . $of, json_encode($found[$probe] ?? array()));
	check($is_at($class_probe, $class_line), 'the same read planted in a class that lives in a class folder, and that another file there loads by path, is found' . $of, json_encode($found[$class_probe] ?? array()));
	check($returns ? $is_at($memory_probe, 4) : !isset($found[$memory_probe]),
		'a class that changed since the last run (its method ' . ($returns ? 'returns' : 'never returns') . ' this time) is read as it is, not as remembered' . $of,
		json_encode($found[$memory_probe] ?? array()));
	check($is_at($twin_probe, 5), 'the same read planted in a class whose name a class folder has too is found' . $of, json_encode($found[$twin_probe] ?? array()));
	check($is_at($trait_probe, 6), 'the same read planted in a trait is found' . $of, json_encode($found[$trait_probe] ?? array()));
	$f = $found[$page_probe] ?? array();
	check(count($f) === 1 && $f[0]['line'] === 3 && $f[0]['variable'] === '$undefvar_nobody_sets' && !isset($found[$part_probe]),
		'a page that reads a name nothing sets is found; the names a page is given, and a file that is part of a page, are not' . $of,
		json_encode(array($f, $found[$part_probe] ?? array())));
	unset($found[$probe], $found[$class_probe], $found[$memory_probe], $found[$twin_probe], $found[$trait_probe], $found[$page_probe]);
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
