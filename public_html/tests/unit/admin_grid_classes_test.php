<?php
/** @joinery-test
 * name: admin_grid_classes
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/adm/*.php, public_html/utils/*.php, public_html/plugins/**admin/*.php, public_html/includes/FormWriterV2Base.php, public_html/includes/PhotoHelper.php, public_html/theme/joinery-system/assets/css/style.css]
 */
/**
 * The admin theme's grid has every column class the admin pages use (B607).
 *
 * The theme writes its own small grid, so a column class it lacks does
 * nothing, without a word: a message's headers ran together on one line.
 *
 * Run: php tests/unit/admin_grid_classes_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = PathHelper::getIncludePath('');
$css = (string)file_get_contents($root . '/theme/joinery-system/assets/css/style.css');
$files = array($root . '/includes/FormWriterV2Base.php', $root . '/includes/PhotoHelper.php');
foreach (array('adm', 'utils') as $dir) {
	$files = array_merge($files, glob($root . "/$dir/*.php"));
}
$files = array_merge($files, glob($root . '/plugins/*/admin/*.php'), glob($root . '/plugins/*/views/admin/*.php'));

section('Every column class used is one the theme has');
$used = array();
foreach ($files as $file) {
	preg_match_all('/\bcol-(?:(?:sm|md|lg|xl|xxl)-)?\d+\b/', (string)file_get_contents($file), $m);
	foreach (array_unique($m[0]) as $class) {
		$used[$class][] = str_replace($root . '/', '', $file);
	}
}
check(count($files) > 100 && count($used) > 5, 'the admin pages are read', count($files) . ' files, ' . count($used) . ' classes');
foreach ($used as $class => $where) {
	check(strpos($css, '.' . $class . ' ') !== false, $class, 'in ' . implode(', ', array_slice($where, 0, 3)));
}

section('Columns that add up to twelve share a line in a row with a gap');
check(preg_match_all('/width: calc\(\(100% \+ var\(--row-gap, 0px\)\) \* var\(--cols, 12\) \/ 12 - var\(--row-gap, 0px\)\);/', $css) === 3, 'the gap comes out of the columns');
foreach (array('g-2' => '0.5rem', 'g-3' => '1rem') as $row => $gap) {
	check(strpos($css, ".row.$row { --row-gap: $gap; column-gap: $gap;") !== false, "$row says its gap to them");
}

harness_finish();
