<?php
/**
 * Prepended to every request of a private copy's web server (private_web.php): writes
 * down which suite asked, that the request began, and at its end the repository files
 * it loaded, the functions it ran, and the file its address names. Returns the
 * function that does it, given the server's folder.
 *
 * @version 1.0
 */
return function ($dir) {
	$named = preg_match('#^([A-Za-z0-9_-]+)/([0-9a-f]+)$#D', (string)($_SERVER['HTTP_X_JOINERY_TEST_SUITE'] ?? ''), $m) === 1;
	$folder = $dir . '/notes/' . ($named ? $m[1] : 'unnamed');
	if (!is_dir($folder)) @mkdir($folder, 0700, true);
	$id = $folder . '/' . ($named ? $m[2] . '-' : '') . bin2hex(random_bytes(8));
	touch($id . '.began');
	$traced = function_exists('xhprof_enable');
	if ($traced) xhprof_enable(XHPROF_FLAGS_NO_BUILTINS);

	$write = function () use ($id, $traced) {
		$functions = null;
		if ($traced && is_array($edges = xhprof_disable())) {
			// As harness_functions_run() reads them.
			$functions = array();
			foreach ($edges as $edge => $_) {
				$at = strrpos($edge, '==>');
				$fn = $at === false ? $edge : substr($edge, $at + 3);
				if (strpos($fn, '/') === false && $fn !== 'main()') $functions[$fn] = true;
			}
			$functions = array_keys($functions);
		}
		$root = dirname(__DIR__, 3) . '/';
		$loaded = get_included_files();
		$path = rawurldecode((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
		$asked = strpos($path, "\0") === false ? realpath($root . 'public_html/' . ltrim($path, '/')) : false;
		if ($asked !== false && is_file($asked)) $loaded[] = $asked;
		$files = array();
		foreach ($loaded as $f) {
			if ($f === __FILE__ || strpos($f, $root) !== 0 || strpos($f, $root . 'vendor/') === 0) continue;
			$files[substr($f, strlen($root))] = true;
		}
		$note = json_encode(array('files' => array_keys($files), 'functions' => $functions), JSON_INVALID_UTF8_SUBSTITUTE);
		// In place at once: a reader never meets half a note.
		if (@file_put_contents($id . '.part', $note) === strlen($note)) rename($id . '.part', $id . '.json');
	};
	// Each step goes behind what is registered by then: the request's own shutdown functions,
	// the ones those register (VaultUnlock's closer is one), and the ones these do.
	$last = function ($steps) use (&$last, $write) {
		if ($steps > 0) register_shutdown_function($last, $steps - 1);
		else $write();
	};
	register_shutdown_function($last, 3);
};
