<?php
/** @joinery-test
 * name: update_time_is_written
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * A model's {prefix}_update_time says when its row was last written, so
 * something has to write it. Either the column is declared 'stamp_on_save'
 * (save() sets it), or code names the column outside its declaration (a
 * model that sets it itself, or SQL that writes it). Fourteen models had the
 * column and nothing wrote it, so it stayed at its insert default or NULL
 * (core audit 2026-12-07).
 *
 * Run: php tests/unit/update_time_is_written_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = PathHelper::getIncludePath('');
$class_files = array_merge(glob($root . 'data/*_class.php'), glob($root . 'plugins/*/data/*_class.php'));

// Every PHP and SQL source outside tests, read once, for the "code writes it" side.
$sources = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
	$path = $file->getPathname();
	if (!preg_match('/\.(php|sql)$/', $path)) continue;
	$rel = substr($path, strlen($root));
	if (preg_match('#^(tests/|plugins/[^/]+/tests/|specs/|vendor/|node_modules/)#', $rel)) continue;
	$text = @file_get_contents($path);
	if ($text !== false) $sources[$rel] = $text;
}

section('Every update time is stamped on save or written by code');

$unwritten = array();
$seen = 0;
foreach ($class_files as $path) {
	$rel = substr($path, strlen($root));
	$src = $sources[$rel] ?? (string)file_get_contents($path);
	if (!preg_match_all("/^\s*'([a-z0-9]+_update_time)'\s*=>\s*array\((.*)$/m", $src, $m, PREG_SET_ORDER)) continue;
	foreach ($m as $decl) {
		$seen++;
		$column = $decl[1];
		if (strpos($decl[2], "'stamp_on_save'") !== false) continue;
		$written = false;
		foreach ($sources as $other_rel => $text) {
			if (strpos($text, $column) === false) continue;
			// The declaration itself does not count; any other mention in the
			// declaring file or elsewhere is code that names it to write it.
			$mentions = substr_count($text, $column);
			if ($other_rel === $rel) $mentions--;
			if ($mentions > 0) { $written = true; break; }
		}
		if (!$written) $unwritten[] = $rel . ': ' . $column;
	}
}
check($seen > 50, 'the update time declarations were found', (string)$seen);
check($unwritten === array(), 'no update time is left unwritten (declare it stamp_on_save)', implode("\n", $unwritten));

section('The models the audit named stamp on save');

foreach (array('EmailTemplate' => 'emt', 'SubscriptionTier' => 'sbt', 'Schedule' => 'sch', 'Plugin' => 'plg', 'Theme' => 'thm', 'BackupHistory' => 'bkh') as $class => $prefix) {
	$spec = $class::$field_specifications[$prefix . '_update_time'] ?? array();
	check(!empty($spec['stamp_on_save']), $class . ' stamps ' . $prefix . '_update_time on save');
}

harness_finish();
