<?php
/** @joinery-test
 * name: server_manager_admin_look_classes
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * The colour and layout classes Server Manager's pages name have a rule in a
 * stylesheet those pages load. The admin theme is not Bootstrap: a class of
 * Bootstrap's it has no rule for (table-warning, alert-light, form-select)
 * marks nothing, and the row it was meant to point out looks like the others.
 * A text size a page names is the one that shows: another class on the same
 * element (.btn-sm) sets a size too, in a stylesheet that loads later.
 *
 * Run: php plugins/server_manager/tests/admin_look_classes_test.php
 *
 * @version 1.1 - every svm-fs-* class wins over the element's other classes
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/tree_walk.php');
harness_boot();

$css = '';
foreach (array('theme/joinery-system/assets/css/style.css', 'assets/css/joinery-styles.css', 'plugins/server_manager/assets/css/server_manager.css') as $sheet) {
	$css .= preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents(PathHelper::getIncludePath($sheet)));
}
$has_rule = function (string $class) use ($css): bool {
	return preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', $css) === 1;
};
$look = '/(?<![\w-])(table-(?:primary|secondary|success|info|warning|danger|light|active)'
	. '|alert-(?:primary|secondary|success|info|warning|danger|light|dark)'
	. '|form-select(?:-sm)?|list-group(?:-item|-flush)?|text-(?:uppercase|break|secondary)|border-start'
	. '|text-nowrap|px-2|fs-\d+|jy-alert[\w-]*'
	. '|svm-(?:row|cell|alert|list|quote|upper|nowrap|break|inline|select|fs)[\w-]*)(?![\w-])/';

section('Every look class used on a page has a rule');
$used = array();
foreach (array('includes', 'views', 'assets/js') as $dir) {
	foreach (tree_walk(PathHelper::getIncludePath('plugins/server_manager/' . $dir)) as $file) {
		if (!in_array($file->getExtension(), array('php', 'js'), true)) { continue; }
		preg_match_all('/class(?:Name)?\s*=\s*(["\'])(.*?)\1/s', (string)file_get_contents($file->getPathname()), $attributes);
		preg_match_all($look, implode("\n", $attributes[2]), $found);
		foreach (array_unique($found[1]) as $class) { $used[$class][] = $file->getFilename(); }
	}
}
ksort($used);
check(count($used) > 10, 'the pages were read', implode(', ', array_keys($used)));
foreach ($used as $class => $files) {
	check($has_rule($class), $class, implode(', ', $files));
}

section('A text size a page names is the one that shows');
// The rules made of one element's own classes that set a text size, in the
// order an admin page loads the sheets: the kit, the plugins, the theme.
$rules = array();
foreach (array('assets/css/joinery-styles.css', 'plugins/server_manager/assets/css/server_manager.css', 'theme/joinery-system/assets/css/style.css') as $sheet) {
	$text = preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents(PathHelper::getIncludePath($sheet)));
	preg_match_all('/([^{}]+)\{([^{}]*)\}/', $text, $blocks, PREG_SET_ORDER);
	foreach ($blocks as $b) {
		if (!preg_match('/(?:^|;)\s*font-size\s*:\s*([^;]+)/', $b[2], $size)) { continue; }
		foreach (explode(',', $b[1]) as $selector) {
			if (!preg_match('/^(?:\.[\w-]+)+$/', trim($selector))) { continue; }
			$rules[] = array(explode('.', ltrim(trim($selector), '.')), trim($size[1]));
		}
	}
}
/** The size an element with these classes gets: the rule naming most of them, the last one of equals. */
$size_of = function (array $classes) use ($rules): string {
	$won = 0;
	$size = '';
	foreach ($rules as $rule) {
		if (count($rule[0]) >= $won && array_diff($rule[0], $classes) === array()) { $won = count($rule[0]); $size = $rule[1]; }
	}
	return $size;
};
check($size_of(array('btn', 'btn-sm')) === '0.8125rem', 'a small button is the theme\'s small size', $size_of(array('btn', 'btn-sm')));
$meant = array('svm-fs-075' => '.75rem', 'svm-fs-100' => '1rem', 'svm-fs-125' => '1.25rem', 'svm-fs-150' => '1.5rem');
$seen = array();
foreach (tree_walk(PathHelper::getIncludePath('plugins/server_manager/includes/node_detail_tabs')) as $file) {
	preg_match_all('/class="([^"]*\bsvm-fs-\d+[^"]*)"/', (string)file_get_contents($file->getPathname()), $attributes);
	foreach ($attributes[1] as $attribute) { $seen[$attribute] = preg_split('/\s+/', trim($attribute)); }
}
check(count($seen) > 5, 'the places that name one were read', (string)count($seen));
foreach ($seen as $attribute => $classes) {
	$named = array_values(array_intersect(array_keys($meant), $classes));
	check(count($named) === 1 && $size_of($classes) === $meant[$named[0]], $attribute, 'shows at ' . $size_of($classes));
}

harness_finish();
