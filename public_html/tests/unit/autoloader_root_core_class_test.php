<?php
/** @joinery-test
 * name: autoloader_root_core_class
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [includes/ClassAutoloader.php]
 */
/**
 * A process running as root takes a core includes/ class from core, never
 * from the theme chain (specs/no_plugin_root.md B8): a theme's or plugin's
 * copy of a core class is a file the web user can write. PublicPage is the
 * class themes replace; each case runs in its own process, since a class
 * loads once.
 *
 * Run: php tests/run.php --filter=autoloader_root_core_class
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$core = realpath(PathHelper::getIncludePath('includes/PublicPage.php'));
$chain = realpath(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
$dir = harness_scratch_dir('autoloader_root_core_class');

function arc_loaded_from(string $dir, string $root): string {
	$script = $dir . '/probe_' . $root . '.php';
	file_put_contents($script, "<?php\n"
		. "require " . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ";\n"
		. "ClassAutoloader::useRootForTest(" . $root . ");\n"
		. "echo class_exists('PublicPage') ? realpath((new ReflectionClass('PublicPage'))->getFileName()) : 'none';\n");
	$out = (string)shell_exec('php ' . escapeshellarg($script) . ' 2>/dev/null');
	$lines = preg_split('/\R/', trim($out));
	return (string)end($lines);
}

section('As root: core\'s copy');

check(arc_loaded_from($dir, 'true') === $core, 'as root PublicPage loads from core includes/', arc_loaded_from($dir, 'true'));

section('Not root: the theme chain\'s copy');

if ($chain === $core) {
	harness_skip('the theme chain contrast', 'the active theme ships no PublicPage here');
} else {
	check(arc_loaded_from($dir, 'false') === $chain, 'a process that is not root loads the theme chain\'s PublicPage', arc_loaded_from($dir, 'false'));
}

section('The rule in the source');

$src = file_get_contents(PathHelper::getIncludePath('includes/ClassAutoloader.php'));
check(strpos($src, 'if (self::$resolving_theme_chain || self::$core_only || self::runs_as_root()) {') !== false,
	'theme_aware_path() answers from core for root before the theme chain is asked');

harness_finish();
