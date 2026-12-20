<?php
/** @joinery-test
 * name: plugin_compatibility_pairs
 * tier: safe
 * env: dev-only
 * needs: []
 * timeout: 120
 * covers: [public_html/plugins/**.php, public_html/plugins/**plugin.json, public_html/includes/**.php, public_html/data/**.php]
 */
/**
 * Every plugin of ours that is built on another (it names it under "uses" in
 * plugin.json, or "extends" it) fits that plugin as the tree stands: no
 * static method or constant it names is missing from the class, and no static
 * call or constructor is given fewer arguments than the class requires.
 *
 * This is the release gate for our own pairs. On a site the compatibility
 * check (includes/PluginCompatibility.php) does not compare two plugins that
 * arrive in the same release: a mismatch between them is ours to catch here,
 * before the release.
 *
 * A rule about the source tree, so it runs on the development box only.
 *
 * Run: php tests/run.php --filter=plugin_compatibility_pairs
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = dirname(__DIR__, 2);
$core = array(PluginCompatibility::surface($root . '/includes'), PluginCompatibility::surface($root . '/data'));

// The check must be able to fail: a call to a method the class lacks is found.
section('The reading finds a missing method');
$probe_uses = array(
	'static' => array(array('PluginCompatibility', 'no_such_method_here', 0, 'probe.php:1'), array('PluginCompatibility', 'surface', 3, 'probe.php:2')),
	'new' => array(), 'const' => array(), 'object' => array(), 'words' => array(), 'paths' => array(),
);
$probe = PluginCompatibility::conflicts($probe_uses, null, $core[0], array());
check(count($probe) === 1, 'a missing static method is found, and more arguments than a method takes is not an alarm', json_encode($probe));
$probe_uses['static'] = array(array('PluginCompatibility', 'conflicts', 1, 'probe.php:3'));
check(count(PluginCompatibility::conflicts($probe_uses, null, $core[0], array())) === 1, 'too few arguments is found');

section('Each declared pair fits');
$surfaces = array();
$pairs = 0;
foreach ((array)glob($root . '/plugins/*/plugin.json') as $manifest_file) {
	$plugin = basename(dirname($manifest_file));
	$manifest = json_decode((string)file_get_contents($manifest_file), true);
	if (!is_array($manifest) || harness_is_fixture_manifest($manifest)) {
		continue;
	}
	$targets = PluginRelations::uses($manifest);
	$parent = PluginRelations::parent($manifest);
	if ($parent !== null) {
		$targets[] = $parent;
	}
	$targets = array_values(array_unique($targets));
	if (!$targets) {
		continue;
	}
	$uses = PluginCompatibility::uses($root . '/plugins/' . $plugin);
	foreach ($targets as $target) {
		if (!is_dir($root . '/plugins/' . $target)) {
			continue;
		}
		$pairs++;
		if (!isset($surfaces[$target])) {
			$surfaces[$target] = PluginCompatibility::surface($root . '/plugins/' . $target);
		}
		$items = PluginCompatibility::conflicts($uses, null, $surfaces[$target], PluginCompatibilityState::othersFor($target));
		check($items === array(), "$plugin fits $target", implode('; ', array_map(array('PluginCompatibility', 'describe'), $items)));
	}
}
check($pairs > 0, 'at least one pair was read', "$pairs pairs");

harness_finish();
