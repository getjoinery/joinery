<?php
/** @joinery-test
 * name: theme_view_address_values
 * tier: safe
 * env: any
 * needs: []
 * covers: theme/**views/*.php, plugins/**serve.php, includes/core_routes.php
 */
/**
 * A theme's copy of a page uses the values its address carries.
 *
 * A route with a placeholder (/blog/tag/{tag}) hands the value to its view in
 * $params. A theme's copy of that view that never reads it shows the same page
 * for every value, and for made-up ones too: a list that is not the one asked
 * for, and one more kept page for each address a stranger makes up.
 *
 * Run: php tests/run.php --only=tests/unit/theme_view_address_values_test.php
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = rtrim(PathHelper::getIncludePath(''), '/');
$files = array('' => $root . '/includes/core_routes.php');
foreach (glob($root . '/plugins/*/serve.php') as $file) {
	$files['plugins/' . basename(dirname($file)) . '/'] = $file;
}

$views = array();   // view file => an address that carries a value
foreach ($files as $prefix => $file) {
	preg_match_all('~[\'"](/[^\'"]*\{[^\'"]*)[\'"]\s*=>\s*(?:array\(|\[)\s*[\'"]view[\'"]\s*=>\s*[\'"]([^\'"]+)[\'"]~', (string)file_get_contents($file), $found, PREG_SET_ORDER);
	foreach ($found as list(, $address, $view)) {
		$views[$prefix . preg_replace('/\.php$/', '', $view) . '.php'] = $address;
	}
}

section('Every theme');
check(isset($views['plugins/joinery_blog/views/blog.php'], $views['plugins/joinery_blog/views/post.php']) && count($views) >= 10,
	'the routes with a value in their address are found', count($views) . ' views');
$copies = 0;
$deaf = array();
foreach ($views as $view => $address) {
	foreach (glob($root . '/theme/*/' . $view) as $copy) {
		$copies++;
		if (strpos((string)file_get_contents($copy), '$params') === false) {
			$deaf[] = substr($copy, strlen($root) + 1) . ' (' . $address . ')';
		}
	}
}
check($deaf === array(), "a theme's copy of a page reads the values of its address", $deaf ? implode(', ', $deaf) : $copies . ' copies');

harness_finish();
