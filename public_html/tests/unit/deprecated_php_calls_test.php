<?php
/** @joinery-test
 * name: deprecated_php_calls
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/**]
 */
/**
 * No code calls a function PHP 8.5 deprecates for doing nothing.
 *
 * Each of these frees something PHP frees by itself, or (setAccessible) allows
 * something always allowed. A call writes a deprecation to the site's log on
 * every request that reaches it, and fails a suite that takes a warning as an
 * error. The fix is to delete the line.
 *
 * Run: php tests/run.php --only=tests/unit/deprecated_php_calls_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

const DEPRECATED_CALLS = array('curl_close', 'curl_share_close', 'finfo_close', 'imagedestroy', 'xml_parser_free', 'setaccessible');

/** Line => name of each deprecated call in a PHP source; strings and comments are not calls. */
function deprecated_calls_in(string $source): array {
	$found = array();
	if (!preg_match('/\b(' . implode('|', DEPRECATED_CALLS) . ')\s*\(/i', $source)) {
		return $found;
	}
	$tokens = array_values(array_filter(token_get_all($source), function ($t) {
		return !is_array($t) || !in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true);
	}));
	foreach ($tokens as $i => $t) {
		if (!is_array($t) || !in_array($t[0], array(T_STRING, T_NAME_FULLY_QUALIFIED), true) || ($tokens[$i + 1] ?? null) !== '(') {
			continue;
		}
		$name = strtolower(ltrim($t[1], '\\'));
		$before = $tokens[$i - 1] ?? null;
		$declares = is_array($before) && $before[0] === T_FUNCTION;
		if (!$declares && in_array($name, DEPRECATED_CALLS, true)) {
			$found[$t[2]] = $name;
		}
	}
	return $found;
}

section('What counts as a call');
check(deprecated_calls_in('<?php curl_close($ch);') === array(1 => 'curl_close'), 'a plain call is found');
check(deprecated_calls_in("<?php\n\$p->setAccessible(true);") === array(2 => 'setaccessible'), 'a method call is found, with its line');
check(deprecated_calls_in('<?php \finfo_close($f);') === array(1 => 'finfo_close'), 'a call by its full name is found');
check(deprecated_calls_in('<?php // curl_close($ch);' . "\n" . '$a = "curl_close(x)";') === array(), 'a comment and a string are not calls');

section('The tree');
$root = PathHelper::getAbsolutePath('');
$files = 0;
$bad = array();
$read = function (string $path) use ($root, &$files, &$bad) {
	// Another suite's scratch plugin may go while this reads the tree.
	$source = @file_get_contents($path);
	if ($source === false) {
		return;
	}
	$files++;
	foreach (deprecated_calls_in($source) as $line => $name) {
		$bad[] = substr($path, strlen(rtrim($root, '/')) + 1) . ':' . $line . ' ' . $name . '()';
	}
};
$own = (array)glob(rtrim($root, '/') . '/*.php');
array_map($read, $own);
check(in_array(rtrim($root, '/') . '/serve.php', $own, true), 'the files beside the folders are read too');
foreach (array('adm', 'ajax', 'api', 'data', 'includes', 'logic', 'migrations', 'plugins', 'tasks', 'tests', 'theme', 'utils', 'views') as $dir) {
	if (!is_dir($root . '/' . $dir)) {
		continue;
	}
	$walk = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS),
		function ($f) { return !$f->isDir() || !in_array($f->getFilename(), array('vendor', 'node_modules'), true); }
	), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
	foreach ($walk as $file) {
		if ($file->getExtension() === 'php') {
			$read($file->getPathname());
		}
	}
}
check($files > 1000, 'the tree was read', $files . ' files');
check($bad === array(), 'no file calls one', implode("\n", $bad));

harness_finish();
