<?php
/** @joinery-test
 * name: autoloader_root_skips_cache
 * tier: safe
 * slow: true
 * parallel: true
 * env: any
 * needs: []
 * covers: [includes/ClassAutoloader.php, public_html/plugins/**includes/*.php]
 */
/**
 * A process running as root builds its class map itself and never reads or
 * writes the cached one; a process under restrictToCore() takes only core's
 * classes from a cached map and requires only core's files
 * (specs/root_loads_no_plugin_class.md WP3). The cached map is a file the web
 * user writes, and whoever reads it requires the file it names for a class.
 * Shown on a box before this rule: an edited cache sent root to a plugin's
 * file for `User`, and restrictToCore() handed out every plugin class a warm
 * cache held.
 *
 * Each case runs in its own process against a cache file of its own
 * (useCacheFileForTest()), never the site's.
 *
 * Run: php tests/run.php --filter=autoloader_root_skips_cache
 *
 * @version 1.1 - restrictToCore($plugin): the one named plugin's classes resolve beside core's while it is
 *                active, no other plugin's, and a later call cannot add one or change which
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$dir = harness_scratch_dir('autoloader_root_skips_cache');
$cache = $dir . '/class_map.json';
$planted = 'RscPlantedNoSuchClass';
$planted_plugin = 'RscPlantedPluginClass';
$planted_climb = 'RscPlantedClimbClass';

/** Run a child that sets up the loader as told and prints one JSON line. */
function rsc_child(string $dir, string $cache, string $setup, string $body): array {
	static $n = 0;
	$script = $dir . '/child_' . (++$n) . '.php';
	file_put_contents($script, "<?php\n"
		. "require " . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ";\n"
		. "ClassAutoloader::useCacheFileForTest(" . var_export($cache, true) . ");\n"
		. $setup . "\n"
		. "\$map = ClassAutoloader::map();\n"
		. "\$plugin = 0; foreach (\$map as \$f) { if (strpos(\$f, '/plugins/') !== false) { \$plugin++; } }\n"
		. $body . "\n"
		. "echo json_encode(\$r + array('entries' => count(\$map), 'plugin_entries' => \$plugin));\n");
	$out = (string)shell_exec('php ' . escapeshellarg($script) . ' 2>/dev/null');
	$lines = preg_split('/\R/', trim($out));
	$r = json_decode((string)end($lines), true);
	return is_array($r) ? $r : array('error' => $out);
}

$has = "\$r = array('planted' => isset(\$map[" . var_export($planted, true) . "]),"
	. " 'planted_plugin' => isset(\$map[" . var_export($planted_plugin, true) . "]),"
	. " 'planted_climb' => isset(\$map[" . var_export($planted_climb, true) . "]));";
// Ask for the planted names, then say whether any plugin file was required.
$asks = $has . "\nclass_exists(" . var_export($planted_plugin, true) . "); class_exists(" . var_export($planted_climb, true) . ");\n"
	. "\$r['plugin_files_required'] = count(array_filter(get_included_files(), function (\$f) { return strpos(\$f, '/plugins/') !== false; }));";

section('A process that is not root writes and reads the cache');

@unlink($cache);
$first = rsc_child($dir, $cache, 'ClassAutoloader::useRootForTest(false);', $has);
check(is_file($cache), 'a process that is not root writes the cached map', json_encode($first));
$payload = json_decode((string)@file_get_contents($cache), true);
check(is_array($payload) && !empty($payload['map']), 'the cached map is readable');
$active_plugin_classes = (int)($first['plugin_entries'] ?? 0);

// The edit: a name nothing declares, sent to a core file that exists. What
// matters is whether a reader takes the cache's word for it.
$payload['map'][$planted] = PathHelper::getIncludePath('data/users_class.php');
// And two names sent to a plugin's file: plainly, and by climbing out of core.
$plugin_file = null;
foreach ($payload['map'] as $path) {
	if (strpos($path, '/plugins/') !== false) { $plugin_file = $path; break; }
}
if ($plugin_file === null) {
	$plugin_file = (string)(glob(PathHelper::getIncludePath('plugins') . '/*/includes/*.php')[0] ?? '');
}
$payload['map'][$planted_plugin] = $plugin_file;
$payload['map'][$planted_climb] = PathHelper::getIncludePath('includes') . '/../' . substr($plugin_file, strlen(rtrim(PathHelper::getIncludePath(''), '/')) + 1);
$payload['built'] = time();
file_put_contents($cache, json_encode($payload));
$edited_hash = md5_file($cache);

$reader = rsc_child($dir, $cache, 'ClassAutoloader::useRootForTest(false);', $has);
check(($reader['planted'] ?? null) === true && ($reader['planted_plugin'] ?? null) === true,
	'a process that is not root takes the edited cache (the contrast)', json_encode($reader));
check(is_file($plugin_file) && realpath($payload['map'][$planted_climb]) === realpath($plugin_file), 'the climbing path names the plugin\'s file');

section('As root: the edited cache is not read');

$root = rsc_child($dir, $cache, 'ClassAutoloader::useRootForTest(true);', $has);
check(($root['planted'] ?? null) === false && ($root['planted_plugin'] ?? null) === false && ($root['planted_climb'] ?? null) === false,
	'as root no planted name is in the map', json_encode($root));
check(($root['entries'] ?? 0) > 100, 'as root the map is built by scanning', json_encode($root));
check(($root['plugin_entries'] ?? -1) === $active_plugin_classes,
	'as root the map still covers the active plugins\' classes (what a tool answers does not change)', json_encode($root));
check(md5_file($cache) === $edited_hash, 'as root the cache file is left as it was');

section('Under restrictToCore(): core\'s part of a warm cache, and no plugin file');

$core = rsc_child($dir, $cache, "ClassAutoloader::useRootForTest(false);\nClassAutoloader::restrictToCore();", $asks);
check(($core['planted_plugin'] ?? null) === false && ($core['planted_climb'] ?? null) === false,
	'under restrictToCore() a name sent to a plugin\'s file is not in the map, climbing or not', json_encode($core));
check(($core['plugin_entries'] ?? -1) === 0, 'under restrictToCore() the map holds no plugin class', json_encode($core));
check(($core['plugin_files_required'] ?? -1) === 0, 'under restrictToCore() asking for those names requires no plugin file', json_encode($core));
check(($core['planted'] ?? null) === true, 'under restrictToCore() the cached map is what was read (no scan paid)', json_encode($core));
check(($core['entries'] ?? 0) > 100, 'under restrictToCore() the map holds core\'s classes', json_encode($core));
check(md5_file($cache) === $edited_hash, 'under restrictToCore() the cache file is left as it was');

$both = rsc_child($dir, $cache, "ClassAutoloader::useRootForTest(true);\nClassAutoloader::restrictToCore();", $has);
check(($both['plugin_entries'] ?? -1) === 0 && ($both['planted'] ?? null) === false,
	'as root under restrictToCore() the map is core\'s alone', json_encode($both));

section('Under restrictToCore(): a plugin\'s file is refused when it is asked for past the map');

// allowPlugin() hands its classes to trusted_path() without passing through
// the map, so this reaches the directory check itself. The plugin is let in
// and a model loaded before the restriction, so the trusted directories were
// worked out with the plugins in them: the restriction has to forget them.
$plugin_name = basename(dirname(dirname($plugin_file)));
$plugin_class = array_search($plugin_file, $payload['map'], true);
if (!is_string($plugin_class) || $plugin_class === $planted_plugin) {
	harness_skip('the directory check', 'no active plugin class in the map here');
} else {
	$past = rsc_child($dir, $cache, 'ClassAutoloader::useRootForTest(false);',
		"ClassAutoloader::allowPlugin(" . var_export($plugin_name, true) . ");\nclass_exists('User');\nClassAutoloader::restrictToCore();\n"
		. "\$r = array('loaded' => class_exists(" . var_export($plugin_class, true) . "),"
		. " 'plugin_files_required' => count(array_filter(get_included_files(), function (\$f) { return strpos(\$f, '/plugins/') !== false; })));");
	check(($past['loaded'] ?? null) === false && ($past['plugin_files_required'] ?? -1) === 0,
		'under restrictToCore() a class let in by allowPlugin() is refused and its file is not required', json_encode($past) . ' ' . $plugin_class);
	$contrast = rsc_child($dir, $cache, 'ClassAutoloader::useRootForTest(false);',
		"\$r = array('loaded' => class_exists(" . var_export($plugin_class, true) . "));");
	check(($contrast['loaded'] ?? null) === true, 'without the restriction that class loads (the contrast)', json_encode($contrast));
}

section('Under restrictToCore($plugin): that one plugin beside core, fixed by the first call');

// Two plugins with a class each in the map: the first is named, the second is the one kept out.
$by_plugin = array();
foreach ($payload['map'] as $class => $file) {
	if (strpos($file, '/plugins/') !== false && $class !== $planted_plugin && preg_match('#/plugins/([^/]+)/(?:includes|data)/#', $file, $m)) {
		$by_plugin[$m[1]] = $by_plugin[$m[1]] ?? $class;
	}
}
if (count($by_plugin) < 2) {
	harness_skip('the one-plugin form', 'fewer than two active plugins with a class here');
} else {
	$names = array_keys($by_plugin);
	list($named, $other) = array($names[0], $names[1]);
	$ask = "\$r = array('named' => class_exists(" . var_export($by_plugin[$named], true) . "), 'other' => class_exists(" . var_export($by_plugin[$other], true) . "), 'core' => class_exists('User'),"
		. " 'dirs' => array_values(array_unique(array_map(function (\$f) { return preg_match('#/plugins/([^/]+)/#', \$f, \$m) ? \$m[1] : ''; },"
		. " array_filter(get_included_files(), function (\$f) { return strpos(\$f, '/plugins/') !== false; })))));";
	foreach (array('false' => 'not root', 'true' => 'as root') as $root => $who) {
		$one = rsc_child($dir, $cache, "ClassAutoloader::useRootForTest($root);\nClassAutoloader::restrictToCore(" . var_export($named, true) . ");", $ask);
		check(($one['named'] ?? null) === true && ($one['core'] ?? null) === true, "$who: the named plugin's class and core's resolve", json_encode($one));
		check(($one['other'] ?? null) === false && ($one['dirs'] ?? null) === array($named), "$who: another plugin's class does not, and no file of another plugin is required", json_encode($one));
		check(($one['plugin_entries'] ?? 0) > 0 && md5_file($cache) === md5(json_encode($payload)), "$who: the map is scanned for it and the cache file is left as it was", json_encode($one));
	}
	$later = rsc_child($dir, $cache, "ClassAutoloader::useRootForTest(true);\nClassAutoloader::restrictToCore();\nClassAutoloader::restrictToCore(" . var_export($named, true) . ");", $ask);
	check(($later['named'] ?? null) === false && ($later['dirs'] ?? null) === array(), 'a later call cannot add a plugin to a core-only process', json_encode($later));
	$swap = rsc_child($dir, $cache, "ClassAutoloader::useRootForTest(true);\nClassAutoloader::restrictToCore(" . var_export($named, true) . ");\nClassAutoloader::restrictToCore(" . var_export($other, true) . ");\nClassAutoloader::allowPlugin(" . var_export($other, true) . ");", $ask);
	check(($swap['named'] ?? null) === true && ($swap['other'] ?? null) === false, 'nor change which one, and allowPlugin() lets no second one in', json_encode($swap));
	// A plugin on disk that is not active: named, its classes still do not resolve, so
	// class_exists() stays the answer to "is this plugin on here" in a paired process.
	$inactive = null;
	foreach ((array)glob(PathHelper::getIncludePath('plugins') . '/*', GLOB_ONLYDIR) as $candidate) {
		$classes = in_array(basename($candidate), $payload['plugins'], true) ? array() : ClassAutoloader::classesUnder(array($candidate . '/includes', $candidate . '/data'));
		if ($classes) {
			$inactive = array(basename($candidate), (string)(is_string(key($classes)) ? key($classes) : reset($classes)));
			break;
		}
	}
	if ($inactive === null) {
		harness_skip('an inactive plugin, named', 'every plugin on disk here is active');
	} else {
		$off = rsc_child($dir, $cache, "ClassAutoloader::useRootForTest(true);\nClassAutoloader::restrictToCore(" . var_export($inactive[0], true) . ");",
			"\$r = array('loaded' => class_exists(" . var_export($inactive[1], true) . "), 'core' => class_exists('User'));");
		check(($off['loaded'] ?? null) === false && ($off['core'] ?? null) === true && ($off['plugin_entries'] ?? -1) === 0,
			'a named plugin that is not active resolves nothing: its classes are held to the rule every process follows', json_encode($off) . ' ' . implode(' ', $inactive));
	}
	$bad = rsc_child($dir, $cache, "ClassAutoloader::useRootForTest(true);\nClassAutoloader::restrictToCore(" . var_export('../' . $named, true) . ");", $ask);
	check(($bad['named'] ?? null) === false && ($bad['plugin_entries'] ?? -1) === 0, 'a name that is not a plain folder name names no plugin', json_encode($bad));
}

section('As root: no cache file is written, and flush() still removes one');

@unlink($cache);
rsc_child($dir, $cache, 'ClassAutoloader::useRootForTest(true);', $has);
check(!is_file($cache), 'as root no cache file is written where there was none');
$cold = rsc_child($dir, $cache, "ClassAutoloader::useRootForTest(false);\nClassAutoloader::restrictToCore();", $has);
check(!is_file($cache), 'under restrictToCore() no cache file is written');
check(($cold['entries'] ?? 0) > 100 && ($cold['plugin_entries'] ?? -1) === 0, 'under restrictToCore() with no cache the map is scanned from core', json_encode($cold));

file_put_contents($cache, json_encode($payload));
$flushed = rsc_child($dir, $cache, 'ClassAutoloader::useRootForTest(true);', "ClassAutoloader::flush();\n\$r = array('gone' => !is_file(" . var_export($cache, true) . "));");
check(($flushed['gone'] ?? null) === true, 'as root flush() deletes the cached map', json_encode($flushed));

section('As root a class still loads');

$loads = rsc_child($dir, $cache, 'ClassAutoloader::useRootForTest(true);', "\$r = array('user' => class_exists('User'), 'multi' => class_exists('MultiUser'));");
check(($loads['user'] ?? null) === true && ($loads['multi'] ?? null) === true, 'as root a core model resolves from the scanned map', json_encode($loads));

harness_finish();
