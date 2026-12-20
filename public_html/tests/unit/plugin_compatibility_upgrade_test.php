<?php
/** @joinery-test
 * name: plugin_compatibility_upgrade
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/DeploymentHelper.php, public_html/includes/PluginCompatibility.php, public_html/utils/plugin_compatibility.php]
 */
/**
 * The upgrade's reading (DeploymentHelper::readCompatibility()): which pairs
 * of plugins it reads between a live tree and a staged one, that it reads
 * with the staged release's own reader, and that a reading that fails is
 * said and not thrown. And how the tool runner answers where a tree has no
 * tool, or a tool that never ends.
 *
 * Both trees are written to a temporary directory: nothing of the site is
 * read and no plugin is loaded or switched.
 *
 * Run: php tests/run.php --filter=plugin_compatibility_upgrade
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$base = sys_get_temp_dir() . '/plugin_compat_up_' . getmypid() . '_' . bin2hex(random_bytes(4));
mkdir($base, 0700, true);
register_shutdown_function(function () use ($base) {
	if (strpos($base, sys_get_temp_dir() . '/plugin_compat_up_') !== 0 || !is_dir($base)) {
		return;
	}
	$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($walk as $f) {
		($f->isDir() && !$f->isLink()) ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
	}
	@rmdir($base);
});
$write = function (string $path, string $body) {
	if (!is_dir(dirname($path))) {
		mkdir(dirname($path), 0700, true);
	}
	file_put_contents($path, $body);
};
$plugin = function (string $tree, string $name, array $manifest, array $files) use ($write, $base) {
	$write("$base/$tree/plugins/$name/plugin.json", json_encode(array('name' => $name, 'version' => '1.0.0') + $manifest));
	foreach ($files as $rel => $body) {
		$write("$base/$tree/plugins/$name/$rel", $body);
	}
};
$with = '<?php class LetterBox { const KEPT = 1; public static function open_box($a) {} }';
$without = '<?php class LetterBox { const KEPT = 1; }';
$caller = '<?php class Report { public static function go() { return LetterBox::open_box(1); } }';

// The live tree: letters with the method, and three plugins that call it.
$plugin('live', 'letters', array(), array('includes/LetterBox.php' => $with));
$plugin('live', 'kept_caller', array('uses' => array('letters')), array('includes/Report.php' => $caller));
$plugin('live', 'shipped_caller', array('uses' => array('letters')), array('includes/Report.php' => $caller));
$plugin('live', 'kept_box', array(), array('includes/OldBox.php' => '<?php class OldBox { }'));
// Staging: letters replaced without the method; kept_caller and kept_box carried over as they were.
$plugin('stage', 'letters', array(), array('includes/LetterBox.php' => $without));
$plugin('stage', 'kept_caller', array('uses' => array('letters')), array('includes/Report.php' => $caller));
$plugin('stage', 'shipped_caller', array('uses' => array('letters')), array('includes/Report.php' => $caller));
$plugin('stage', 'kept_box', array(), array('includes/OldBox.php' => '<?php class OldBox { }'));
$plugin('stage', 'shipped_on_kept', array('extends' => 'kept_box'), array('includes/New.php' => '<?php class NewThing { function go() { return OldBox::never_had(); } }'));
$plugin('stage', 'no_target_here', array('uses' => array('absent')), array('includes/A.php' => '<?php class A { function go() { return Gone::x(); } }'));
mkdir("$base/stage/data", 0700, true);
mkdir("$base/stage/includes", 0700, true);
// A kept plugin that calls its own method of a name the replaced target lost.
$plugin('live', 'own_method', array('uses' => array('letters')), array('includes/Card.php' => '<?php class Card { function render() {} function go() { return $this->render(); } }'));
$plugin('stage', 'own_method', array('uses' => array('letters')), array('includes/Card.php' => '<?php class Card { function render() {} function go() { return $this->render(); } }'));
file_put_contents("$base/live/plugins/letters/includes/LetterBox.php", '<?php class LetterBox { const KEPT = 1; public static function open_box($a) {} function render() {} }');
$kept = array('kept_caller', 'kept_box', 'own_method');

section('Before the staged reader is there');
check(class_exists('PluginCompatibility', false) === false, 'nothing has loaded the reader yet');
$none = DeploymentHelper::readCompatibility("$base/live", "$base/stage", $kept);
check($none['findings'] === array() && strpos($none['error'], 'no includes/PluginCompatibility.php') !== false, 'a staged release without the reader is said, with no findings', json_encode($none));
check(class_exists('PluginCompatibility', false) === false, 'and the live reader was not loaded in its place');

section('A staged reader that does not parse');
$write("$base/stage/includes/PluginCompatibility.php", '<?php class PluginCompatibility { public static function ');
$bad = DeploymentHelper::readCompatibility("$base/live", "$base/stage", $kept);
check($bad['findings'] === array() && strpos($bad['error'], 'the reading failed') === 0, 'is said and not thrown', json_encode($bad));

section('The pairs that are read');
copy(PathHelper::getAbsolutePath('includes/PluginCompatibility.php'), "$base/stage/includes/PluginCompatibility.php");
$read = DeploymentHelper::readCompatibility("$base/live", "$base/stage", $kept);
check($read['error'] === '', 'the reading ends without an error', $read['error']);
check(realpath((new ReflectionClass('PluginCompatibility'))->getFileName()) === realpath("$base/stage/includes/PluginCompatibility.php"),
	'the reader that ran is the staged release\'s', (new ReflectionClass('PluginCompatibility'))->getFileName());
$found = array();
foreach ($read['findings'] as $name => $items) {
	foreach ($items as $item) {
		$found[] = $name . ': ' . $item['kind'] . ' ' . $item['name'];
	}
}
sort($found);
check(in_array('kept_caller: method LetterBox::open_box', $found, true), 'a kept plugin against a replaced one: the method it lost is found', json_encode($found));
check(in_array('shipped_on_kept: method OldBox::never_had', $found, true), 'a replaced plugin against a kept one: a static method the kept one never had is found', json_encode($found));
check(!isset($read['findings']['own_method']), 'a method the kept plugin has itself is not said to be lost with the target\'s of the same name', json_encode($read['findings']['own_method'] ?? null));
check(count($found) === 2, 'two plugins of the same release are not read against each other, nor a plugin whose target is absent', json_encode($found));
check(($read['findings']['kept_caller'][0]['target'] ?? '') === 'letters' && ($read['findings']['kept_caller'][0]['where'] ?? '') !== '', 'an item names its target and where', json_encode($read['findings']['kept_caller'] ?? null));
check(count($read['lines']) === 2 && strpos($read['lines'][0], ':') !== false, 'and there is a line per item for the transcript', json_encode($read['lines']));
$again = DeploymentHelper::readCompatibility("$base/live", "$base/stage", $kept);
check($again['findings'] == $read['findings'], 'a second reading in the same process does not declare the reader twice', $again['error']);
$all_kept = DeploymentHelper::readCompatibility("$base/live", "$base/stage", array('letters', 'kept_caller', 'shipped_caller', 'kept_box', 'shipped_on_kept', 'own_method'));
check($all_kept['findings'] === array(), 'where both sides are kept nothing is read', json_encode($all_kept['findings']));

section('The tool runner');
$no_tool = DeploymentHelper::runCompatibilityTool("$base/live", '--back-on');
check($no_tool['tool'] === false && $no_tool['ran'] === false && $no_tool['reason'] !== '', 'a tree without the tool: said, nothing run', json_encode($no_tool));
$wrong = DeploymentHelper::runCompatibilityTool("$base/live", '--anything');
check($wrong['ran'] === false && $wrong['reason'] === 'unknown mode', 'only the two modes are run', json_encode($wrong));
$source = (string)file_get_contents(PathHelper::getAbsolutePath('utils/plugin_compatibility.php'));
check(strpos($source, "php_sapi_name() !== 'cli'") !== false && strpos($source, "php_sapi_name() !== 'cli'") < strpos($source, 'require_once'),
	'the tool answers only on the command line, before it loads anything');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0 && is_executable('/usr/bin/timeout')) {
	$write("$base/live/utils/plugin_compatibility.php", "<?php\necho \"COMPAT_LINE: first was switched off\\nCOMPAT_DONE: first off\\n\"; flush();\nif ((\$argv[1] ?? '') === '--off') { echo strlen(stream_get_contents(STDIN)) > 10 ? \"COMPAT_LINE: findings arrived\\n\" : ''; }\necho \"COMPAT_END\\n\";\n");
	$ok = DeploymentHelper::runCompatibilityTool("$base/live", '--off', array('format' => 1, 'release' => '9.9.9', 'findings' => array('first' => array())));
	check($ok['ran'] === true && $ok['done'] === array('first' => 'off') && $ok['lines'] === array('first was switched off', 'findings arrived'),
		'a tool that ends: its lines, what it handled, and the findings reached its standard input', json_encode($ok));
	$write("$base/live/utils/plugin_compatibility.php", "<?php\necho \"COMPAT_LINE: first was switched off\\nCOMPAT_DONE: first off\\n\"; flush();\nexit(3);\n");
	$died = DeploymentHelper::runCompatibilityTool("$base/live", '--off', array('format' => 1, 'findings' => array()));
	check($died['ran'] === false && $died['done'] === array('first' => 'off') && strpos($died['reason'], 'exit 3') !== false, 'a tool that dies part-way: what it had handled is still known', json_encode($died));
	// Something the tool started keeps its output open after the tool is gone.
	$write("$base/live/utils/plugin_compatibility.php", "<?php\necho \"COMPAT_DONE: first off\\nCOMPAT_END\\n\"; flush();\nexec('setsid sleep 20 >&1 2>&1 &');\n");
	$started = microtime(true);
	$held = DeploymentHelper::runCompatibilityTool("$base/live", '--back-on', null, 3);
	check(microtime(true) - $started < 10 && $held['ran'] === true && $held['done'] === array('first' => 'off'),
		'an output pipe something else still holds is not waited on past the deadline', json_encode($held) . ' ' . round(microtime(true) - $started, 1) . 's');
} else {
	check(true, 'the tool runner is run only where this process is not root (skipped)');
}

harness_finish();
