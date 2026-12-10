<?php
/** @joinery-test
 * name: entry_working_directory
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [includes/**]
 */
/**
 * A tool started in a folder someone else writes loads core's files, not that
 * folder's.
 *
 * PHP looks for require('X.php') along include_path, whose default starts with
 * '.', the directory the process was started in. Core has two dozen such bare
 * names, so a tool run from uploads or /tmp would load a planted ThemeHelper.php
 * (or PathHelper.php, SystemBase.php, ...) before any other protection runs.
 * PathHelper.php takes '.' off the path before it asks for anything.
 *
 * Core's own files ask for each other by __DIR__, so they do not rely on that
 * guard. A child process is started in a folder holding a planted file for
 * every file in includes/, and entered at each file that could be a tool's
 * first require; no planted file may run.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$includes = dirname(PathHelper::getIncludePath('includes/PathHelper.php'));
$bare = array();
foreach (glob($includes . '/*.php') as $file) {
	if (preg_match_all('/^\s*(?:require|include)(?:_once)?\s*\(?\s*[\'"]([A-Za-z0-9_]+\.php)[\'"]/m', (string)file_get_contents($file), $m)) {
		foreach ($m[1] as $name) { $bare[$name] = true; }
	}
}
// Core's own files name what they ask for by __DIR__; a bare name is found
// only by the include_path, which is the guard and not the rule.
check($bare === array(), 'no file in includes/ asks for another by a bare name', implode(' ', array_keys($bare)));
foreach (glob($includes . '/*.php') as $file) { $bare[basename($file)] = true; }

$dir = harness_scratch_dir('entry_cwd');
$mark = $dir . '/ran';
foreach (array_keys($bare) as $name) {
	file_put_contents($dir . '/' . $name, '<?php file_put_contents(' . var_export($mark, true) . ', ' . var_export($name . "\n", true) . ', FILE_APPEND);' . "\n");
}

section('Started in a folder of planted files');
check(count($bare) >= 100, 'a planted file stands for every file in includes/ (' . count($bare) . ')');

$load = 'class_exists("SessionControl"); class_exists("EmailTemplateRenderer"); class_exists("Activation"); class_exists("LibraryFunctions"); class_exists("DbConnector"); echo "DONE";';
// Every file that used to ask by a bare name is a door of its own.
foreach (array('PathHelper.php', 'Globalvars.php', 'DbConnector.php', 'SystemBase.php', 'LibraryFunctions.php', 'SessionControl.php', 'Activation.php', 'EmailMessage.php', 'EmailTemplateRenderer.php') as $entry) {
	@unlink($mark);
	$proc = proc_open(array(PHP_BINARY, '-r', 'require ' . var_export($includes . '/' . $entry, true) . '; ' . $load),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $dir);
	$out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]);
	proc_close($proc);
	check(strpos((string)$out, 'DONE') !== false, 'entered at ' . $entry . ', core loads', substr((string)$err, 0, 300));
	$ran = is_file($mark) ? trim((string)file_get_contents($mark)) : '';
	check($ran === '', 'and no planted file ran', str_replace("\n", ' ', $ran));
}

section('The path itself');
$relative = array_filter(explode(PATH_SEPARATOR, (string)get_include_path()), function ($d) { return $d === '' || $d[0] !== '/'; });
check($relative === array(), 'include_path holds whole paths only once PathHelper is loaded', get_include_path());
$head = (string)file_get_contents($includes . '/PathHelper.php', false, null, 0, 1500);
check(strpos($head, 'set_include_path(') !== false && strpos($head, 'set_include_path(') < strpos($head, 'require_once('),
	'PathHelper.php sets it before its first require');

harness_finish();
