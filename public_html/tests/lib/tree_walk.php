<?php
/**
 * How a suite walks the site's folders.
 *
 * Suites run side by side on one tree, and some of them put a plugin or theme folder
 * into it for as long as they run. A plain walk beside one crashes when the folder goes
 * between being listed and being opened, or judges a file that was put there on purpose
 * to be bad. tree_walk() does neither.
 *
 * tests/estate/harness_contract_test.php holds every suite that can run beside those to it.
 *
 * @version 1.0
 */

/**
 * Everything under $dir, as SplFileInfo by path, without other suites' throwaway plugins
 * and themes. $mode is a RecursiveIteratorIterator mode. $into, given the SplFileInfo,
 * says whether a file is wanted or a folder is entered.
 */
function tree_walk(string $dir, int $mode = RecursiveIteratorIterator::LEAVES_ONLY, ?callable $into = null): RecursiveIteratorIterator {
	$all = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
	$wanted = new RecursiveCallbackFilterIterator($all, function ($f, $path, $it) use ($into) {
		if ($it->hasChildren() && tree_walk_is_fixture((string)$path)) return false;
		return $into === null || $into($f);
	});
	return new RecursiveIteratorIterator($wanted, $mode, RecursiveIteratorIterator::CATCH_GET_CHILD);
}

/** Is this folder a plugin or theme a suite made for its run? The harness tells one by its manifest. */
function tree_walk_is_fixture(string $path): bool {
	$kind = basename(dirname($path));
	if ($kind !== 'plugins' && $kind !== 'theme') return false;
	if (harness_is_fixture_plugin_path($path . '/')) return true;
	$manifest = @file_get_contents($path . '/' . ($kind === 'theme' ? 'theme' : 'plugin') . '.json');
	return $manifest !== false && harness_is_fixture_manifest(json_decode($manifest, true));
}
