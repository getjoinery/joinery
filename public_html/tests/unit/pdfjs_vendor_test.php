<?php
/** @joinery-test
 * name: pdfjs_vendor
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/assets/vendor/pdfjs/**, public_html/assets/js/joinery-pdf-pages.js]
 */
/**
 * The vendored pdf.js (assets/vendor/pdfjs) and the one script that names it
 * (assets/js/joinery-pdf-pages.js).
 *
 * What must not happen: a vendored file changing without its pin, the files
 * that run a PDF's own JavaScript arriving with an upgrade, a script here
 * needing eval (the site's script policy has none), a module or a WebAssembly
 * file served as a type a browser will not run.
 *
 * Drawing itself needs a browser and is checked by hand on an upgrade
 * (the README says how).
 *
 * Run: php tests/unit/pdfjs_vendor_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$dir = PathHelper::getIncludePath('assets/vendor/pdfjs');
$readme = (string)@file_get_contents($dir . '/README.md');
$script = (string)@file_get_contents(PathHelper::getIncludePath('assets/js/joinery-pdf-pages.js'));

section('The pins');

check(preg_match('/pdfjs-dist@(\d+\.\d+\.\d+)/', $readme, $m) === 1, 'the README names the package and its version');
$version = $m[1] ?? '';
check(strpos($script, "var PDFJS_VERSION = '" . $version . "';") !== false, 'joinery-pdf-pages.js names the same version', $version);

$pinned = 0;
preg_match_all('/^  (\S+)\s+([0-9a-f]{64})$/m', $readme, $pins, PREG_SET_ORDER);
foreach ($pins as $pin) {
	$pinned++;
	$file = $dir . '/' . $pin[1];
	check(is_file($file) && hash_file('sha256', $file) === $pin[2], $pin[1] . ' is the file its pin names');
}
check($pinned === 8, 'eight files are pinned one by one', (string)$pinned);

$listing = function (string $folder): string {
	$lines = array();
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $f) {
		$lines['./' . ltrim(substr($f->getPathname(), strlen($folder)), '/')] = hash_file('sha256', $f->getPathname());
	}
	ksort($lines, SORT_STRING);
	$out = '';
	foreach ($lines as $name => $hash) $out .= $hash . '  ' . $name . "\n";
	return hash('sha256', $out);
};
foreach (array('cmaps', 'standard_fonts') as $folder) {
	check(preg_match('/^  ' . $folder . '\/ \(\d+ files[^)]*\)\s+([0-9a-f]{64})$/m', $readme, $m) === 1 && $listing($dir . '/' . $folder) === $m[1],
		$folder . '/ is the folder its pin names');
}

section('What is not shipped');

$names = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
	$names[] = substr($f->getPathname(), strlen($dir) + 1);
}
$unwanted = array_values(array_filter($names, function ($n) {
	return (bool)preg_match('/sandbox|quickjs|renderer|\.map$|^web\/|viewer/i', $n);
}));
check($unwanted === array(), 'nothing that runs a PDF\'s own JavaScript, no second worker, no viewer, no source map', implode(' ', $unwanted));
$known = array();
foreach ($names as $n) {
	if (!preg_match('/^(README\.md|LICENSE|pdf\.min\.mjs|pdf\.worker\.min\.mjs|cmaps\/[^\/]+|standard_fonts\/[^\/]+|iccs\/[^\/]+|wasm\/[^\/]+)$/', $n)) $known[] = $n;
}
check($known === array(), 'every file is one the README accounts for', implode(' ', $known));
foreach (array('LICENSE', 'cmaps/LICENSE', 'iccs/LICENSE', 'standard_fonts/LICENSE_FOXIT', 'standard_fonts/LICENSE_LIBERATION', 'wasm/LICENSE_JBIG2', 'wasm/LICENSE_OPENJPEG', 'wasm/LICENSE_QCMS') as $licence) {
	check(is_file($dir . '/' . $licence), $licence . ' is shipped with what it covers');
}

section('The script policy');

foreach (array('pdf.min.mjs', 'pdf.worker.min.mjs') as $file) {
	$source = (string)@file_get_contents($dir . '/' . $file);
	check($source !== '' && !preg_match('/\beval\s*\(|new\s+Function\s*\(/', $source), $file . ' uses neither eval nor new Function');
}
check(!preg_match('/\beval\s*\(|new\s+Function\s*\(|innerHTML/', $script), 'nor does joinery-pdf-pages.js, which writes no markup either');
check(strpos($script, 'pdf.sandbox') === false && strpos($script, 'rendererSrc') === false && strpos($script, 'enableScripting') === false,
	'and it names neither the script sandbox nor the second worker');
check(strpos($script, 'enableXfa: false') !== false, 'forms are not built into live fields');

$named = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PathHelper::getIncludePath('assets/js'), FilesystemIterator::SKIP_DOTS)) as $f) {
	if (substr($f->getFilename(), -3) === '.js' && strpos((string)file_get_contents($f->getPathname()), 'vendor/pdfjs') !== false) $named[] = $f->getFilename();
}
check($named === array('joinery-pdf-pages.js'), 'one core script names the vendored folder', implode(' ', $named));

section('How the files are served');

check(RouteHelper::getMimeType('pdf.min.mjs') === 'application/javascript', 'a module is served as JavaScript, or no browser runs it');
check(RouteHelper::getMimeType('qcms_bg.wasm') === 'application/wasm', 'WebAssembly is served as WebAssembly');

harness_finish();
