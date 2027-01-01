<?php
/** @joinery-test
 * name: extension_download
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/includes/AbstractExtensionManager.php, public_html/includes/PackageInstallPage.php, public_html/adm/logic/admin_plugins_logic.php, public_html/adm/logic/admin_themes_logic.php]
 */
/**
 * Downloading an installed plugin or theme: the ZIP holds what a package
 * ships, under one folder named after it, and the upload box takes it back.
 *
 * Run: php tests/unit/extension_download_test.php
 *
 * @version 1.1 - an upload started from one row refuses another package's ZIP
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();

$root = PathHelper::getAbsolutePath('');
$pick = function (string $dir, string $manifest) use ($root): string {
	foreach (glob(rtrim($root, '/') . '/' . $dir . '/*/' . $manifest) ?: array() as $path) {
		$name = basename(dirname($path));
		if (strpos($name, '_fixture_') === false) { // another test's, and gone in a moment
			return $name;
		}
	}
	return '';
};

$cases = array(
	array('plugin', PluginManager::getInstance(), 'plugins', $pick('plugins', 'plugin.json'), 'plugin.json'),
	array('theme', ThemeManager::getInstance(), 'theme', $pick('theme', 'theme.json'), 'theme.json'),
);

foreach ($cases as $case) {
	list($kind, $manager, $dir, $name, $manifest_file) = $case;
	section("A $kind downloads as a ZIP the upload box takes back");
	if ($name === '') {
		check(true, "no $kind in this tree, nothing to pack");
		continue;
	}

	$zip_path = $manager->exportZip($name);
	$zip = new ZipArchive();
	check($zip->open($zip_path) === true, "$name: the download opens as a ZIP");
	$entries = array();
	for ($i = 0; $i < $zip->numFiles; $i++) {
		$entries[] = (string)$zip->getNameIndex($i);
	}
	$zip->close();

	$outside = array_filter($entries, function ($e) use ($name) { return strpos($e, $name . '/') !== 0; });
	check(count($outside) === 0, "$name: every entry sits under one folder named after it", implode(', ', array_slice($outside, 0, 3)));
	check(in_array($name . '/' . $manifest_file, $entries, true), "$name: $manifest_file is in it");

	$debris = array_filter($entries, function ($e) {
		return (bool)preg_match('~/(\.git|cache|logs|uploads|backups|specs|\.claude|node_modules)/~', preg_replace('~^[^/]+/vendor/.*$~', '', $e))
			|| basename($e) === '.gitignore';
	});
	check(count($debris) === 0, "$name: nothing a package leaves out is in it", implode(', ', array_slice($debris, 0, 3)));

	$on_disk = 0;
	$prefix = 'public_html/' . $dir . '/' . $name . '/';
	$base = PathHelper::getAbsolutePath($dir . '/' . $name);
	foreach (tree_walk($base) as $f) {
		if ($f->isLink() || !$f->isFile()) { continue; }
		$rel = substr($f->getPathname(), strlen($base) + 1);
		$pair = in_array($rel, array(PackageSignature::MANIFEST_NAME, PackageSignature::SIGNATURE_NAME), true);
		if ($pair || !PackageSignature::excluded($prefix . $rel)) { $on_disk++; }
	}
	check(count($entries) === $on_disk, "$name: every shipped file on disk is in it", count($entries) . ' in the ZIP, ' . $on_disk . ' on disk');

	$staged = null;
	try {
		$staged = $manager->stage($zip_path);
		check($staged['name'] === $name, "$name: the upload check reads it back as $name", (string)$staged['name']);
		check(is_file($staged['dir'] . '/' . $manifest_file), "$name: the staged copy holds $manifest_file");
	} catch (Exception $e) {
		check(false, "$name: the upload check takes the download", $e->getMessage());
	}
	if ($staged !== null) {
		$parent = dirname($staged['dir']);
		shell_exec('rm -rf ' . escapeshellarg($parent));
	}
	@unlink($zip_path);
}

section('An upload started from one row refuses a ZIP that holds another package');
$plugin_name = $pick('plugins', 'plugin.json');
if ($plugin_name !== '') {
	$zip_path = PluginManager::getInstance()->exportZip($plugin_name);
	$staging = PathHelper::getSiteRoot() . '/uploads/staging';
	$before = count(glob($staging . '/plugin_*') ?: array());
	$sentence = '';
	try {
		PackageInstallPage::upload('plugin', $zip_path, 0, 'some_other_plugin');
	} catch (Exception $e) {
		$sentence = $e->getMessage();
	}
	check(strpos($sentence, "holds '" . $plugin_name . "'") !== false && strpos($sentence, 'some_other_plugin') !== false,
		'the refusal names both packages', $sentence);
	check(count(glob($staging . '/plugin_*') ?: array()) === $before, 'and nothing is left in staging');
	@unlink($zip_path);
} else {
	check(true, 'no plugin in this tree, nothing to upload');
}

section('A name that is not an installed folder is refused');
foreach (array('../includes', 'a/b', '', 'no_such_extension_here') as $bad) {
	$refused = false;
	try {
		$path = PluginManager::getInstance()->exportZip($bad);
		@unlink($path);
	} catch (Exception $e) {
		$refused = true;
	}
	check($refused, "'" . $bad . "' is refused");
}

harness_finish();
