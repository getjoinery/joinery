<?php
/** @joinery-test
 * name: vendor_as_delivered
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 */
/**
 * The libraries in vendor/ are what their makers delivered.
 *
 * vendor/ is in no repository. A file changed there by hand works on this
 * computer and is on no site, so a fault it hides is seen by nobody here.
 * Composer keeps the archives it installed from: every PHP file of every
 * installed package is compared with its archive. A package whose archive is
 * not in Composer's folder any more is not compared, and is named.
 *
 * Run: php tests/run.php safe --filter=vendor_as_delivered
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$vendor = rtrim(PathHelper::getComposerVendorPath(), '/');
$installed = is_file($vendor . '/composer/installed.json') ? json_decode((string)file_get_contents($vendor . '/composer/installed.json'), true) : null;
$cache = (getenv('COMPOSER_CACHE_DIR') ?: (getenv('HOME') ?: '/nonexistent') . '/.cache/composer') . '/files';
if (!is_array($installed) || !is_dir($cache) || !class_exists('ZipArchive')) {
	harness_skip('no installed libraries, no folder of Composer archives, or no zip reader here');
	harness_finish();
}

section('Each library against the archive it came from');
$compared = 0;
$without = array();
foreach ($installed['packages'] ?? array() as $package) {
	$name = (string)$package['name'];
	$archives = glob($cache . '/' . $name . '/*.zip') ?: array();
	$reference = (string)($package['dist']['reference'] ?? '');
	$home = realpath($vendor . '/composer/' . ($package['install-path'] ?? ''));
	$best = null;
	foreach ($archives as $archive) {
		$zip = new ZipArchive();
		if ($zip->open($archive) !== true) { continue; }
		// An archive of this very version holds composer.json in a folder named after its commit.
		$top = (string)strtok((string)$zip->getNameIndex(0), '/');
		if ($reference === '' || strpos($top, substr($reference, 0, 7)) === false) { continue; }
		$best = array();
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$entry = (string)$zip->getNameIndex($i);
			if (substr($entry, -4) !== '.php') { continue; }
			$file = $home . substr($entry, strlen($top));
			if (!is_file($file) || (string)file_get_contents($file) !== (string)$zip->getFromIndex($i)) { $best[] = substr($entry, strlen($top) + 1); }
		}
		break;
	}
	if ($best === null) { $without[] = $name; continue; }
	$compared++;
	if ($best) { check(false, $name . ' is as delivered', implode(', ', array_slice($best, 0, 5))); }
}
check($compared > 0, $compared . ' libraries compared');
echo '    not compared, no archive of their version here: ' . ($without ? implode(', ', $without) : 'none') . "\n";

harness_finish();
