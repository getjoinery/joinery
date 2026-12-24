<?php
/**
 * Find variables read where they may never have been set, in a given set of
 * PHP files, with Psalm.
 *
 * PHP only warns about such a read when the path that skips the assignment
 * actually runs, so a site meets it long after the edit that caused it (an
 * event page on one site read a session count set only in the other branch of
 * an if). validate_php_file.php checks names, not paths through the code, so
 * it never sees these. Psalm follows every path.
 *
 * Two things keep its answer usable here:
 *
 * - Psalm stops checking variables after any include it cannot resolve to a
 *   file, because that file might have set them. Every include here is
 *   PathHelper::getIncludePath(...), so it would check almost nothing. The
 *   files are analyzed as copies in which each include whose target is not a
 *   plain string is replaced by null, line for line, so a finding's line is
 *   the original's. A variable that only an included file sets is reported
 *   as undefined; that is rare, and naming it before the include is clearer
 *   anyway.
 * - Only the findings that mean a read of something never set are kept:
 *   UndefinedVariable (inside a function), PossiblyUndefinedVariable and
 *   PossiblyUndefinedGlobalVariable. UndefinedGlobalVariable is dropped: a
 *   view or admin page runs inside the router's scope, which sets variables
 *   such as $is_valid_page that Psalm cannot see. Superglobals are dropped,
 *   and so is a finding on the line Psalm first saw the variable: an array
 *   built by assignment ($page_vars['x'] = ...), which PHP allows.
 *
 * Psalm is not part of the platform. It is found at $JOINERY_PSALM, or under
 * ~/tools/psalm (composer require --dev vimeo/psalm there).
 *
 * @version 1.4 - a Psalm run has a memory limit (UNDEFVAR_MEMORY_LIMIT) and is killed alone when it goes over
 * @version 1.3 - a checked file inside a class folder is left out of that folder (Psalm held its class twice and,
 *   keeping the original, checked none of the copy and reported nothing); api/apiv1.php is given so api_error() is
 *   known to never return
 * @version 1.2.1 - no tracked plugin folder at all (git refused) throws: the run fails rather than check less
 * @version 1.2 - Psalm's extra folders are the plugin folders git tracks, never a test's throwaway plugin that can vanish mid-run
 * @version 1.1 - a Psalm run that does not finish is run once more after its cache is cleared
 * @version 1.0
 */

/** The Psalm executable, or null where none is installed. */
function undefvar_psalm_bin(): ?string {
	$candidates = array();
	$env = trim((string)getenv('JOINERY_PSALM'));
	if ($env !== '') { $candidates[] = $env; }
	$home = trim((string)getenv('HOME'));
	if ($home !== '') { $candidates[] = $home . '/tools/psalm/vendor/bin/psalm'; }
	$candidates[] = '/home/user1/tools/psalm/vendor/bin/psalm';
	foreach ($candidates as $bin) {
		if (is_file($bin) && is_executable($bin)) { return $bin; }
	}
	return null;
}

/**
 * Psalm's cache directory for this check (about 1 GB), owned by the running
 * user, since Psalm touches its own cache files: in that user's home, or for a
 * user whose home is not writable (the web server's), a directory of its own
 * under the site's test cache. Never the temp directory, which is RAM here.
 */
function undefvar_cache_dir(): string {
	$home = trim((string)getenv('HOME'));
	if ($home !== '' && is_writable($home)) {
		$dir = $home . '/.cache/joinery_undefined_variables';
	} else {
		$dir = harness_shared_dir('undefined_variables') . '/uid' . (int)posix_geteuid();
	}
	if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
	return $dir;
}

/** How many files one Psalm run is given: with some 500 its workers are killed for memory. */
const UNDEFVAR_FILES_AT_ONCE = 90;

/** The memory one Psalm run and its workers may hold together, as systemd writes it; a full group takes about 3 GB. */
const UNDEFVAR_MEMORY_LIMIT = '5G';

/**
 * The start of a shell command that gives what follows it $limit of memory, its
 * child processes included, and no swap. Over the limit the kernel kills that
 * command alone (exit 137), where without one it runs the whole machine out.
 * Empty where this user has no systemd user manager to ask (the web server's
 * user, or cron with nobody signed in): the command then runs unlimited.
 */
function undefvar_memory_cap(string $limit = UNDEFVAR_MEMORY_LIMIT): string {
	// Named, since cron and a bare environment do not carry it.
	$runtime = '/run/user/' . (int)posix_geteuid();
	if (!is_dir($runtime)) { return ''; }
	// Its own reading of $name in an argument is off: the command gets what it was given.
	$cap = 'XDG_RUNTIME_DIR=' . escapeshellarg($runtime) . ' systemd-run --user --scope --quiet --expand-environment=no'
		. ' -p MemoryMax=' . escapeshellarg($limit) . ' -p MemorySwapMax=0 -p OOMPolicy=kill ';
	exec($cap . 'true 2>/dev/null', $said, $rc);
	return $rc === 0 ? $cap : '';
}

/** How large Psalm's cache may grow before a run starts it afresh. */
const UNDEFVAR_CACHE_LIMIT_BYTES = 8 * 1024 * 1024 * 1024;

/** What Psalm's cache takes on disk; 0 when it cannot be measured. */
function undefvar_cache_bytes(string $cache): int {
	return (int)shell_exec('du -sk ' . escapeshellarg($cache) . ' 2>/dev/null') * 1024;
}

/**
 * The repo-relative PHP files a check covers out of a changed set: existing
 * files under public_html/ or maintenance_scripts/, not vendored code, specs
 * or the test estate (whose suites share one global scope by design).
 */
function undefvar_files_to_check(array $changed, string $repo_root): array {
	$out = array();
	foreach ($changed as $rel) {
		$rel = (string)$rel;
		if (substr($rel, -4) !== '.php' || !is_file($repo_root . '/' . $rel)) { continue; }
		if (!preg_match('#^(public_html|maintenance_scripts)/#', $rel)) { continue; }
		if (preg_match('#(^|/)(vendor|node_modules|specs|tests)/#', $rel)) { continue; }
		$out[] = $rel;
	}
	sort($out);
	return array_values(array_unique($out));
}

/**
 * The source with every include/require whose target is not one plain string
 * literal replaced by null, keeping each line where it was.
 */
function undefvar_strip_dynamic_includes(string $src): string {
	$tokens = token_get_all($src);
	$n = count($tokens);
	$out = '';
	$includes = array(T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE);
	for ($i = 0; $i < $n; $i++) {
		$tok = $tokens[$i];
		if (!is_array($tok) || !in_array($tok[0], $includes, true)) {
			$out .= is_array($tok) ? $tok[1] : $tok;
			continue;
		}
		// The include's expression runs to the ; or , that ends it, or to the
		// ) that closes an enclosing call.
		$expr = '';
		$depth = 0;
		$parts = 0;
		$literal = true;
		for ($j = $i + 1; $j < $n; $j++) {
			$x = $tokens[$j];
			if (!is_array($x)) {
				if ($x === '(') { $depth++; }
				elseif ($x === ')') { if ($depth === 0) { break; } $depth--; }
				elseif (($x === ';' || $x === ',') && $depth === 0) { break; }
				else { $literal = false; }
			} elseif (!in_array($x[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
				$parts++;
				if ($x[0] !== T_CONSTANT_ENCAPSED_STRING) { $literal = false; }
			}
			$expr .= is_array($x) ? $x[1] : $x;
		}
		if ($literal && $parts === 1) {
			$out .= $tok[1];
			continue;
		}
		$out .= 'null' . str_repeat("\n", substr_count($expr, "\n"));
		$i = $j - 1;
	}
	return $out;
}

/**
 * The files among $originals (real paths) that sit inside one of the folders
 * $extra_dirs, which Psalm would otherwise read a second time.
 */
function undefvar_held_twice(array $originals, array $extra_dirs): array {
	$twice = array();
	foreach ($originals as $real) {
		foreach ($extra_dirs as $dir) {
			$dir_real = realpath($dir);
			if ($dir_real !== false && strpos((string)$real, $dir_real . '/') === 0) { $twice[] = (string)$real; break; }
		}
	}
	return $twice;
}

/**
 * Check $files (each label => the file's path; the label, normally its
 * repo-relative path, is what findings name) and return the findings, each
 * array('file', 'line', 'type', 'variable', 'message'). Throws when Psalm could
 * not run. $work is a directory this call may fill; $cache keeps Psalm's cache
 * between runs. Classes resolve from the tree at $repo_root.
 * $stands_for names, by label, the tree file a source is an altered copy of
 * (a test's planted class), where that is not the source itself.
 */
function undefvar_check(array $files, string $repo_root, string $work, string $cache, array $stands_for = array()): array {
	if (!$files) { return array(); }
	$bin = undefvar_psalm_bin();
	if ($bin === null) { throw new RuntimeException('Psalm is not installed (set JOINERY_PSALM, or install it under ~/tools/psalm)'); }

	$copies = array();   // copy path => label
	$originals = array(); // the real path of each file a copy stands for
	$n = 0;
	foreach ($files as $label => $source) {
		// Numbered, so two labels never share a copy, and kept under the
		// label's own name so a finding reads naturally while debugging.
		$copy = $work . '/tree/' . (++$n) . '/' . basename((string)$label);
		if (!is_dir(dirname($copy)) && !@mkdir(dirname($copy), 0770, true) && !is_dir(dirname($copy))) {
			throw new RuntimeException('could not create ' . dirname($copy));
		}
		file_put_contents($copy, undefvar_strip_dynamic_includes((string)file_get_contents($source)));
		$copies[realpath($copy)] = (string)$label;
		$real = realpath((string)($stands_for[$label] ?? $source));
		if ($real !== false) { $originals[$real] = true; }
	}

	// Classes resolve from the real tree: core and every plugin's data/ and
	// includes/. Without them Psalm abandons a function at its first unknown
	// class and checks nothing after it. Only plugin folders git tracks: a
	// test's throwaway plugin (plugins/zzinstid, a sandbox fixture) comes and
	// goes while this runs, and a folder gone by the time Psalm reads its
	// config fails the run. A plugin not yet committed loses nothing: its
	// edited and new files are among the copies above, classes included.
	$web = $repo_root . '/public_html';
	$extra = array($web . '/includes', $web . '/data');
	$tracked = (string)shell_exec('git -C ' . escapeshellarg($repo_root) . ' ls-files -z -- '
		. escapeshellarg('public_html/plugins/*/data/*') . ' ' . escapeshellarg('public_html/plugins/*/includes/*') . ' 2>/dev/null');
	$plugin_dirs = array();
	foreach (explode("\0", $tracked) as $file) {
		if (preg_match('#^public_html/plugins/[^/]+/(data|includes)/#', $file, $m)) {
			$plugin_dirs[$repo_root . '/' . substr($m[0], 0, -1)] = true;
		}
	}
	if (!$plugin_dirs) {
		// Git said nothing (refused the folder, say). Run without plugin classes
		// and Psalm would stop at the first one and pass having checked less.
		throw new RuntimeException('git ls-files named no plugin data/ or includes/ folder under ' . $repo_root
			. '; the plugins\' classes could not be listed for Psalm');
	}
	ksort($plugin_dirs);
	foreach (array_keys($plugin_dirs) as $dir) {
		if (is_dir($dir)) {
			$extra[] = $dir;
		}
	}
	// The API's own functions, api_error() above all: it never returns, and a
	// catch block that ends in it leaves nothing unset. Unknown to Psalm, the
	// call would count as one that returns. A project file, since Psalm makes
	// a function global only from one; its own findings name no copy and are
	// dropped.
	$extra_files = array();
	if (is_file($web . '/api/apiv1.php') && !isset($originals[(string)realpath($web . '/api/apiv1.php')])) {
		$extra_files[] = $web . '/api/apiv1.php';
	}
	$x = function ($s) { return htmlspecialchars($s, ENT_QUOTES | ENT_XML1); };
	$xml = '<?xml version="1.0"?>' . "\n"
		. '<psalm errorLevel="1" findUnusedCode="false" findUnusedBaselineEntry="false" phpVersion="8.5"'
		. ' allFunctionsGlobal="true" resolveFromConfigFile="false" cacheDirectory="' . $x($cache) . '">' . "\n<projectFiles>\n";
	foreach (array_keys($copies) as $copy) { $xml .= '<file name="' . $x($copy) . '"/>' . "\n"; }
	foreach ($extra_files as $file) { $xml .= '<file name="' . $x($file) . '"/>' . "\n"; }
	$xml .= "</projectFiles>\n<extraFiles>\n";
	foreach ($extra as $dir) { $xml .= '<directory name="' . $x($dir) . '"/>' . "\n"; }
	// A checked file that lives in one of those folders is left out of them:
	// Psalm would otherwise hold its class twice, the copy and the original,
	// keep whichever it met first, and where that was the original check
	// none of the copy's methods and report nothing for the file.
	$twice = undefvar_held_twice(array_keys($originals), $extra);
	if ($twice) {
		$xml .= "<ignoreFiles>\n";
		foreach ($twice as $real) { $xml .= '<file name="' . $x($real) . '"/>' . "\n"; }
		$xml .= "</ignoreFiles>\n";
	}
	$xml .= "</extraFiles>\n</psalm>\n";
	file_put_contents($work . '/psalm.xml', $xml);

	// Psalm keeps every version of every file it has read and removes none: 1
	// to 4 GB a day here. Past the limit the whole cache goes, never a part,
	// since its folders refer to each other.
	if (undefvar_cache_bytes($cache) > UNDEFVAR_CACHE_LIMIT_BYTES) {
		exec('nice ' . escapeshellarg($bin) . ' -c ' . escapeshellarg($work . '/psalm.xml') . ' --clear-cache 2>&1');
	}

	$report = $work . '/report.json';
	@unlink($report);
	$cap = undefvar_memory_cap();
	$cmd = $cap . 'nice ' . escapeshellarg($bin) . ' -c ' . escapeshellarg($work . '/psalm.xml')
		. ' --threads=2 --no-progress --monochrome --output-format=json --report=' . escapeshellarg($report) . ' 2>&1; exit $?';
	// Psalm's cache of a class file can fall behind the file (an edit that
	// moves a closure, seen as 'Expecting ...:closure to have storage'), and
	// Psalm then dies on a tree it checks cleanly from nothing. So a run that
	// does not finish is run once more after the cache is cleared; only a
	// second failure is the suite's.
	$issues = null;
	$rc = 0;
	$output = array();
	foreach (array(false, true) as $retry) {
		if ($retry) {
			exec('nice ' . escapeshellarg($bin) . ' -c ' . escapeshellarg($work . '/psalm.xml') . ' --clear-cache 2>&1');
			@unlink($report);
		}
		$output = array();
		exec($cmd, $output, $rc);
		if ($cap !== '' && $rc === 137) {
			// Not the cache's doing: an empty one takes more memory, not less.
			throw new RuntimeException('Psalm was killed (exit 137), which is what going over its memory limit of '
				. UNDEFVAR_MEMORY_LIMIT . ' does; it was given ' . count($files) . ' file(s)');
		}
		// Psalm exits 2 when it found issues, which at errorLevel 1 is always.
		$issues = is_file($report) ? json_decode((string)file_get_contents($report), true) : null;
		if (is_array($issues) && ($rc === 0 || $rc === 2)) {
			break;
		}
	}
	if (!is_array($issues) || ($rc !== 0 && $rc !== 2)) {
		$said = array_values(array_filter($output, function ($l) { return $l !== '' && $l[0] !== '['; }));
		throw new RuntimeException('Psalm did not finish (exit ' . $rc . '): ' . mb_substr(implode(' ', array_slice($said, 0, 4)), 0, 600));
	}

	return undefvar_findings($issues, function ($path) use ($copies) {
		$real = realpath($path) ?: $path;
		return $copies[$real] ?? null;
	});
}

/**
 * The findings kept out of Psalm's JSON issues, each array('file', 'line',
 * 'type', 'variable', 'message'). $repo_path maps an issue's file path to the
 * repo-relative file it stands for, or null for one that is not being checked.
 *
 * Besides superglobals, a finding on the very line Psalm first saw the
 * variable is dropped: that is an array built by assignment
 * ($page_vars['x'] = ...), which PHP allows without a warning.
 */
function undefvar_findings(array $issues, callable $repo_path): array {
	$keep = array('UndefinedVariable', 'PossiblyUndefinedVariable', 'PossiblyUndefinedGlobalVariable');
	$findings = array();
	foreach ($issues as $issue) {
		$type = (string)($issue['type'] ?? '');
		if (!in_array($type, $keep, true)) { continue; }
		$file = $repo_path((string)($issue['file_path'] ?? ''));
		if ($file === null) { continue; }
		$message = (string)($issue['message'] ?? '');
		$line = (int)($issue['line_from'] ?? 0);
		if (preg_match('/\$(_[A-Z]+|GLOBALS)\b/', $message)) { continue; }
		if (preg_match('/first seen on line (\d+)/', $message, $m) && (int)$m[1] === $line) { continue; }
		$variable = preg_match('/\$(\w+)/', $message, $m) ? '$' . $m[1] : '?';
		$findings[] = array('file' => $file, 'line' => $line, 'type' => $type, 'variable' => $variable, 'message' => $message);
	}
	usort($findings, function ($a, $b) { return array($a['file'], $a['line']) <=> array($b['file'], $b['line']); });
	return $findings;
}
