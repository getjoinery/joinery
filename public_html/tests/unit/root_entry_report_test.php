<?php
/** @joinery-test
 * name: root_entry_report
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [includes/RootEntry.php, includes/PathHelper.php]
 */
/**
 * The report that comes before the rule (specs/root_loads_no_plugin_class.md
 * D8): a script root starts that is not one of root's own tools is noted, one
 * line per script, in root's directory for the site, and nothing else
 * changes. This suite does not run as root, so it drives the two halves
 * directly: which scripts count as unlisted, and how a note is kept. The
 * run as real root is a box check.
 *
 * Run: php tests/run.php --filter=root_entry_report
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$site = PathHelper::getSiteRoot();
$dir = harness_scratch_dir('root_entry_report');

section('Every listed tool exists and is not noted');

foreach (RootEntry::ROOT_TOOLS as $tool) {
	$path = $site . '/' . $tool;
	if (!is_file($path)) {
		// A plugin's tool is absent where the plugin is not on disk.
		check(strpos($tool, 'public_html/plugins/') === 0, 'a listed tool that is missing is a plugin\'s: ' . $tool);
		continue;
	}
	check(RootEntry::listed($path, $site) === true, 'listed, so not noted: ' . $tool);
}

section('What is noted, and under what name');

check(RootEntry::label($site . '/maintenance_scripts/sysadmin_tools/site_census.php', $site) === 'maintenance_scripts/sysadmin_tools/site_census.php',
	'a script under the site root is named by its path under it');
check(RootEntry::listed($site . '/public_html/utils/../utils/upgrade.php', $site) === true, 'the path is resolved before it is compared');
check(RootEntry::label(__FILE__, $site) === 'public_html/tests/unit/root_entry_report_test.php', 'a test script is noted by its own path, like any other', (string)RootEntry::label(__FILE__, $site));
check(RootEntry::label('', $site) === '(no entry script)', 'a process with no script is named as such');
check(RootEntry::label('Standard input code', $site) === '(no entry script)', 'php -r has no script file');
// A site of this suite's own, so what is outside it is certain.
$mini = $dir . '/minisite';
@mkdir($mini . '/public_html/utils', 0755, true);
file_put_contents($mini . '/public_html/utils/upgrade.php', "<?php\n");
file_put_contents($mini . '/public_html/utils/other.php', "<?php\n");
check(RootEntry::listed($mini . '/public_html/utils/upgrade.php', $mini) === true, 'in that site its upgrade.php is the listed tool');
check(RootEntry::label($mini . '/public_html/utils/other.php', $mini) === 'public_html/utils/other.php', 'and another script there is noted by its path');
@mkdir($dir . '/elsewhere/public_html/utils', 0755, true);
$outside = $dir . '/elsewhere/public_html/utils/upgrade.php';
file_put_contents($outside, "<?php\n");
check(RootEntry::listed($outside, $mini) === false && RootEntry::label($outside, $mini) === realpath($outside), 'a file named like a listed tool outside the site is noted, by its full path', (string)RootEntry::label($outside, $mini));
$odd = $dir . "/elsewhere/od\td.php";
file_put_contents($odd, "<?php\n");
$odd_label = (string)RootEntry::label($odd, $mini);
check($odd_label !== '' && strpos($odd_label, "\t") === false, 'a name is one line of printable text', $odd_label);

check(RootEntry::listed('', $site) === false && RootEntry::listed($site . '/maintenance_scripts/sysadmin_tools/site_census.php', $site) === false, 'no script, and an unlisted one, are not root\'s tools');
check(RootEntry::listed($site . '/maintenance_scripts/sysadmin_tools/set_recovery_key.php', $site) === false, 'the recovery key report only reads, so it is not listed');
// What the fleet's notes named (WP9): four are root's own and listed; the
// rest become the web user when the rule acts.
foreach (array('public_html/utils/composer_prune.php', 'public_html/utils/verify_package.php', 'public_html/tests/run.php',
	'public_html/plugins/server_manager/includes/package_fix_auto.php') as $named) {
	check(in_array($named, RootEntry::ROOT_TOOLS, true), 'named by the fleet and root\'s own, so listed: ' . $named);
}
check(RootEntry::listed($site . '/public_html/utils/agent_control.php', $site) === false, 'agent_control.php only writes a setting, so it is not listed');
check(RootEntry::listed($site . '/public_html/utils/fleet_enroll.php', $site) === false, 'fleet_enroll.php only writes settings, so it is not listed');
check(RootEntry::listed($site . '/public_html/tests/unit/root_entry_report_test.php', $site) === false && RootEntry::label($site . '/public_html/tests/unit/root_entry_report_test.php', $site) === 'public_html/tests/unit/root_entry_report_test.php',
	'a suite is not the runner: it is still noted, by its own path, so an old tests/* line hides nothing');
check(count(RootEntry::ROOT_TOOLS) === 15, 'the list is fifteen tools; a new one is a decision', (string)count(RootEntry::ROOT_TOOLS));
check(RootEntry::entryScript() === realpath(__FILE__) || RootEntry::entryScript() === __FILE__, 'the entry script is the file PHP opened, as an absolute path', RootEntry::entryScript());
$from_elsewhere = trim((string)shell_exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && php -r ' . escapeshellarg('require "lib/../../includes/PathHelper.php"; echo "[" . RootEntry::entryScript() . "]";') . ' 2>/dev/null'));
check($from_elsewhere === '[]', 'php -r has no entry script', $from_elsewhere);
$child = $dir . '/moves.php';
file_put_contents($child, "<?php chdir('/'); require " . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . "; echo RootEntry::entryScript();\n");
$moved = trim((string)shell_exec('cd ' . escapeshellarg($dir) . ' && php moves.php 2>/dev/null'));
check($moved === realpath($child), 'a script started by a relative path that then changes directory is still named', $moved);

section('A note is kept once per script');

$notes = $dir . '/root';
mkdir($notes, 0755, true);
check(RootEntry::note('a/b.php', $notes) === true, 'the first note of a script is written');
check(RootEntry::note('a/b.php', $notes) === false, 'the second is not');
check(RootEntry::note('a/c.php', $notes) === true, 'another script gets its own line');
$noted = RootEntry::noted($notes);
check(count($noted) === 2 && $noted[0]['script'] === 'a/b.php' && $noted[1]['script'] === 'a/c.php', 'noted() gives them back in order', json_encode($noted));
check(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $noted[0]['time']) === 1, 'each with the time it was first seen');
check((fileperms($notes . '/' . RootEntry::NOTES_FILE) & 0777) === 0640, 'the file is not world-readable');

section('It never follows a link, and stops at its cap');

$linked = $dir . '/linked';
mkdir($linked, 0755, true);
$target = $dir . '/target.txt';
file_put_contents($target, "untouched\n");
symlink($target, $linked . '/' . RootEntry::NOTES_FILE);
check(RootEntry::note('a/b.php', $linked) === false && file_get_contents($target) === "untouched\n", 'a link under the file\'s name is not written through');
check(RootEntry::noted($linked) === array(), 'nor read through');
check(RootEntry::note('a/b.php', $dir . '/no_such_dir') === false, 'a missing directory writes nothing');

$full = $dir . '/full';
mkdir($full, 0755, true);
$lines = '';
for ($i = 0; $i < RootEntry::MAX_NOTES; $i++) {
	$lines .= "2026-01-01 00:00:00\tscript_$i.php\n";
}
file_put_contents($full . '/' . RootEntry::NOTES_FILE, $lines);
check(RootEntry::note('one_more.php', $full) === false && count(RootEntry::noted($full)) === RootEntry::MAX_NOTES, 'a full file takes no more notes');

$outside_dir = $dir . '/outside_cap';
mkdir($outside_dir, 0755, true);
for ($i = 0; $i < RootEntry::MAX_OUTSIDE_NOTES + 5; $i++) {
	RootEntry::note('/tmp/run_' . $i . '/script.php', $outside_dir);
}
check(count(RootEntry::noted($outside_dir)) === RootEntry::MAX_OUTSIDE_NOTES, 'scripts outside the site take only their own share', (string)count(RootEntry::noted($outside_dir)));
check(RootEntry::note('public_html/utils/late.php', $outside_dir) === true, 'and a script under the tree still gets its line after that');

section('A busy file is not waited for');

$busy = $dir . '/busy';
mkdir($busy, 0755, true);
RootEntry::note('first.php', $busy);
$holder = fopen($busy . '/' . RootEntry::NOTES_FILE, 'c+');
flock($holder, LOCK_EX);
$started = microtime(true);
$wrote = RootEntry::note('second.php', $busy);
check($wrote === false && (microtime(true) - $started) < 1.0, 'a note that finds the file locked gives up at once');
flock($holder, LOCK_UN);
fclose($holder);
check(RootEntry::note('second.php', $busy) === true, 'and is written by the next run');

section('Where it is asked, and that it changes nothing here');

$src = file_get_contents(PathHelper::getIncludePath('includes/PathHelper.php'));
check(preg_match('/ClassAutoloader::register\(\);\s+(?:\/\/[^\n]*\n)+if \(PHP_SAPI === \'cli\' && function_exists\(\'posix_geteuid\'\) && posix_geteuid\(\) === 0\) \{\s+try \{\s+RootEntry::check\(\);\s+\} catch \(Throwable \$e\) \{\s+\}/', $src) === 1,
	'PathHelper asks once, after the class loader is registered, only on the command line as root, inside a try');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
	RootState::$override = $notes;
	$before = RootEntry::noted($notes);
	RootEntry::check();
	check(RootEntry::noted($notes) === $before, 'a process that is not root notes nothing');
	RootState::$override = null;
}

harness_finish();
