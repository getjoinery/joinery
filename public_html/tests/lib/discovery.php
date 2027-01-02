<?php
/**
 * Shared test discovery — used by the CLI runner (tests/run.php), the web
 * dashboard (tests/index.php), and the tests_run API action. Finds every file
 * under tests/ and plugins/{plugin}/tests/ that carries a @joinery-test header
 * (declared tests) and, alongside them, files that look like tests but have no
 * header (undeclared). Reads headers only — never executes a test.
 */

require_once(__DIR__ . '/harness.php'); // harness_parse_metadata()

/**
 * The PHP CLI binary, regardless of the SAPI we are running under. Under
 * php-fpm (how the web dashboard is served) PHP_BINARY is the fpm binary
 * (e.g. /usr/sbin/php-fpm8.3), which prints usage instead of executing a
 * script — so a spawned `tests/run.php` never runs. Derive the CLI binary
 * instead: PHP_BINARY when we ARE the CLI, else PHP_BINDIR/php if executable,
 * else the bare 'php' (resolved via PATH). No new setting — zero-config.
 */
function harness_php_cli() {
	if (PHP_SAPI === 'cli') return PHP_BINARY;
	$candidate = PHP_BINDIR . '/php';
	return is_executable($candidate) ? $candidate : 'php';
}

/** Recursively collect *.php and *.sh files under a directory. */
function harness_discover_dir($dir) {
	$out = array();
	if (!is_dir($dir)) return $out;
	// A suite's throwaway plugin can go while this lists it.
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
	foreach ($it as $file) {
		$path = $file->getPathname();
		$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
		if ($ext === 'php' || $ext === 'sh') $out[] = $path;
	}
	return $out;
}

/** Harness infrastructure, fixtures, tooling, dashboards — never tests. NOTE:
 *  'run.php' is deliberately NOT excluded by basename — the product and
 *  subscription-tier suites are named run.php and are declared live tests. The
 *  discovery runner itself (tests/run.php) is excluded by exact path in
 *  harness_discover() instead. */
function harness_is_excluded_path($path) {
	foreach (array('/lib/', '/fixtures/', '/tools/', '/manual/') as $d) {
		if (strpos($path, $d) !== false) return true;
	}
	$excl_files = array('api_test_harness.php', 'index.php', 'run_all.php',
		'run_multi.php', 'run_automated.php', 'ModelTester.php', 'MultiModelTester.php',
		'setting_ctl.php', 'menu_probe.php');
	return in_array(basename($path), $excl_files, true);
}

/** Repo-relative path for display. */
function harness_rel($path, $root) {
	return (strpos($path, $root) === 0) ? ltrim(substr($path, strlen($root)), '/') : $path;
}

/**
 * Pure: a suite's covers, with what it reads by walking folders added. A walk
 * finds its files at run time, so nothing records them: a suite that walks and
 * names no folder in its covers (a glob with **) depends on the whole of
 * public_html, and any change there runs it. One that walks less says so by
 * declaring that folder's glob. HARNESS_WALKING_CALLS are the platform's own
 * functions that walk it for their caller: a suite that asks one walks too.
 */
const HARNESS_WALKING_CALLS = 'AccessDeclarations::(?:pages|actions|models|problems)|JoineryDocs::(?:documents|read|search)|PageOutline::codeTexts';
function harness_covers_with_walk(string $source, array $covers): array {
	if (!preg_match('/new\s+\\\\?RecursiveDirectoryIterator\b|\btree_walk\s*\(|\b(?:' . HARNESS_WALKING_CALLS . ')\s*\(/', $source)) return $covers;
	foreach ($covers as $glob) {
		if (strpos($glob, '**') !== false) return $covers;
	}
	$covers[] = 'public_html/**';
	return $covers;
}

/**
 * Discover tests under $root (public_html). Returns
 * ['declared' => [{path, meta}], 'undeclared' => [path, ...]] with paths sorted.
 * $core_only: core's own tests/ and no plugin's, which is where the deploy
 * tier's suites come from. They run on a live site, root's among them, and
 * what a plugin folder holds there may be the site's own.
 */
function harness_discover($root, $core_only = false) {
	$scan = harness_discover_dir($root . '/tests');
	foreach ($core_only ? array() : glob($root . '/plugins/*/tests', GLOB_ONLYDIR) as $ptests) {
		$scan = array_merge($scan, harness_discover_dir($ptests));
	}
	sort($scan);

	$runner_path = $root . '/tests/run.php'; // the discovery runner itself, never a test
	$declared = array();
	$undeclared = array();
	foreach ($scan as $path) {
		if ($path === $runner_path) continue;
		if (harness_is_excluded_path($path)) continue;
		$meta = harness_parse_metadata($path);
		if ($meta) {
			if (substr($path, -4) === '.php') {
				$meta['covers'] = harness_covers_with_walk((string)file_get_contents($path), $meta['covers']);
			}
			$declared[] = array('path' => $path, 'meta' => $meta);
		} else {
			$base = basename($path);
			if (preg_match('/_test\.php$/', $base) || preg_match('/^test_.*\.php$/', $base)
				|| preg_match('/_gate\.sh$/', $base)) {
				$undeclared[] = $path;
			}
		}
	}
	return array('declared' => $declared, 'undeclared' => $undeclared);
}
