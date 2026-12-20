<?php
/**
 * @joinery-test
 * name: harness_plugin_manifests
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/tests/lib/harness.php]
 *
 * harness_plugin_manifests() and harness_theme_manifests() list our own
 * manifests: another suite's fixture is left out, a broken manifest is not. And every suite that
 * reads them all asks it.
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('What it lists');
$dir = harness_scratch_dir('plugin_manifests');
foreach (array(
	'ours'    => '{"name": "Ours", "version": "1.0.0", "description": "A plugin"}',
	'fixture' => '{"name": "F", "version": "1.0.0", "description": "Harness fixture; safe to delete"}',
	'broken'  => '{"name": ',
) as $name => $json) {
	mkdir("$dir/$name");
	file_put_contents("$dir/$name/plugin.json", $json);
}
mkdir("$dir/no_manifest");
$listed = harness_plugin_manifests($dir);
check(array_map(function ($p) { return basename(dirname($p)); }, array_keys($listed)) === array('broken', 'ours'),
	'a fixture plugin is left out and a broken manifest is kept', json_encode(array_keys($listed)));
check($listed["$dir/broken/plugin.json"] === null, 'a manifest that does not parse is null');
check(($listed["$dir/ours/plugin.json"]['name'] ?? null) === 'Ours', 'one that does is its contents');
check(count(harness_plugin_manifests()) > 5 && count(harness_theme_manifests()) > 0, 'with no folder named they list this site\'s plugins and themes');

section('Every suite that reads them all asks it');
$root = rtrim(PathHelper::getIncludePath(''), '/');
$globbing = array();
$suites = new AppendIterator();
foreach (array_merge(array("$root/tests"), glob("$root/plugins/*/tests", GLOB_ONLYDIR) ?: array()) as $tests_dir) {
	$suites->append(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tests_dir, FilesystemIterator::SKIP_DOTS)));
}
foreach ($suites as $file) {
	if ($file->getExtension() === 'php' && strpos($file->getPathname(), "$root/tests/lib/") !== 0
			&& preg_match('#glob\([^;]*/\*/(plugin|theme)\.json#', (string)@file_get_contents($file->getPathname()))) {
		$globbing[] = substr($file->getPathname(), strlen($root) + 1);
	}
}
check($globbing === array(), 'none globs the manifests itself; use harness_plugin_manifests() or harness_theme_manifests()', implode(', ', $globbing));

harness_finish();
