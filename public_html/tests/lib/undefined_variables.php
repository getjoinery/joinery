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
 *   UndefinedVariable (inside a function), PossiblyUndefinedVariable,
 *   PossiblyUndefinedGlobalVariable, and UndefinedGlobalVariable (a page's own
 *   code) but for the names a page is given by what includes it (undefvar_given()).
 *   Superglobals are dropped,
 *   and so is a finding on the line Psalm first saw the variable: an array
 *   built by assignment ($page_vars['x'] = ...), which PHP allows.
 *
 * Psalm is not part of the platform. It is found at $JOINERY_PSALM, or under
 * ~/tools/psalm (composer require --dev vimeo/psalm there).
 *
 * Three things keep it quick from one run to the next. Psalm keeps what it
 * learned of a file until the file's text changes, but drops all of it when its
 * settings change, and keeps it apart for each folder it is started from. So:
 *
 * - The files to check are named on Psalm's command line, never in its settings.
 * - The class folders and the checked files are copied to one fixed place
 *   (undefvar_lay_site()), and Psalm is started there, whichever tree is checked.
 * - A checked file stands at its own path in that copy, so a class exists once.
 *   Psalm checks nothing inside the second copy of a class it meets, and says
 *   nothing of it; a class file that loads another by path (require_once of
 *   __DIR__ . '/LibraryFunctions.php') is enough to make it meet both. For the
 *   same reason a checked class whose name another file uses too is renamed in
 *   the copy (undefvar_name_twins_apart()). It is as silent about a trait no
 *   checked class uses, so each gets one there (undefvar_use_traits()).
 *
 * @version 1.6 - a page's read of a name it never sets is reported, but for the names a page is given (undefvar_given())
 * @version 1.5 - what Psalm learned is kept from one list of files, and one tree, to the next; a checked class that
 *   another file loads by path, or whose name another file uses too, is checked (Psalm met it twice and skipped it), and so
 *   is a trait; the size limit clears all of
 *   the cache, not one tree's part of it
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
 * The directory this check keeps Psalm's cache and its copy of the code in,
 * owned by the running user, since Psalm touches its own cache files: in that
 * user's home, or for a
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

/** The memory one Psalm run and its workers may hold together, as systemd writes it; a full group takes about 1.2 GB, more when there is no cache yet. */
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

/** How large Psalm's cache may grow before a run starts it afresh; it holds one version of each file, some 300 MB. */
const UNDEFVAR_CACHE_LIMIT_BYTES = 2 * 1024 * 1024 * 1024;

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
 * The folders classes resolve from, repo-relative: core's and every plugin's
 * data/ and includes/. Without them Psalm abandons a function at its first
 * unknown class and checks nothing after it. Only plugin folders git tracks: a
 * test's throwaway plugin (plugins/zzinstid, a sandbox fixture) comes and goes
 * while this runs. A plugin not yet committed loses nothing: its edited and new
 * files are among the checked ones, classes included.
 */
function undefvar_class_dirs(string $repo_root): array {
	$tracked = (string)shell_exec('git -C ' . escapeshellarg($repo_root) . ' ls-files -z -- '
		. escapeshellarg('public_html/plugins/*/data/*') . ' ' . escapeshellarg('public_html/plugins/*/includes/*') . ' 2>/dev/null');
	$dirs = array();
	foreach (explode("\0", $tracked) as $file) {
		if (preg_match('#^(public_html/plugins/[^/]+/(?:data|includes))/#', $file, $m)) { $dirs[$m[1]] = true; }
	}
	if (!$dirs) {
		// Git said nothing (refused the folder, say). Run without plugin classes
		// and Psalm would stop at the first one and pass having checked less.
		throw new RuntimeException('git ls-files named no plugin data/ or includes/ folder under ' . $repo_root
			. '; the plugins\' classes could not be listed for Psalm');
	}
	$dirs['public_html/includes'] = $dirs['public_html/data'] = true;
	ksort($dirs);
	return array_values(array_filter(array_keys($dirs), function ($dir) use ($repo_root) { return is_dir($repo_root . '/' . $dir); }));
}

/** The names of the classes, interfaces, traits and enums a PHP source defines, lower case. */
function undefvar_classes_in(string $src): array {
	preg_match_all('/^[ \t]*(?:#\[[^\]]*\][ \t]*)*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/im', $src, $m);
	return array_values(array_unique(array_map('strtolower', $m[1])));
}

/**
 * The source with, after its last line, a class for each trait it defines that
 * uses the trait: Psalm reads a trait's methods only through a class it checks,
 * and says nothing of a trait that has none. The class has a parent, an empty
 * one: in a class with none, Psalm stops reading a method at a parent:: call.
 */
function undefvar_use_traits(string $src): string {
	if (!preg_match_all('/^[ \t]*(?:#\[[^\]]*\][ \t]*)*trait\s+(\w+)/im', $src, $m)) { return $src; }
	$tokens = token_get_all($src);
	$last = end($tokens);
	if (is_array($last) && in_array($last[0], array(T_CLOSE_TAG, T_INLINE_HTML), true)) { $src .= "\n<?php"; }
	foreach (array_unique($m[1]) as $trait) {
		$src .= "\nabstract class UndefvarParent_$trait { }\nabstract class UndefvarUses_$trait extends UndefvarParent_$trait { use $trait; }";
	}
	return $src . "\n";
}

/**
 * Give each class of the checked files $rels that another file of $site defines
 * too (every theme has a PublicPage) a name of its own in the checked copy:
 * Psalm checks nothing inside the second class of a name. Lines stay where they
 * were. One file keeps the name, one that is not checked where there is one, so
 * the rest of the code still finds a class by it.
 */
function undefvar_name_twins_apart(string $site, array $rels): void {
	$names = array();
	foreach ($rels as $rel) {
		foreach (undefvar_classes_in((string)file_get_contents($site . '/' . $rel)) as $name) { $names[$name] = true; }
	}
	if (!$names) { return; }
	exec('grep -rliE --include=' . escapeshellarg('*.php') . ' ' . escapeshellarg('^[[:space:]]*(#\[[^]]*\][[:space:]]*)*((abstract|final|readonly)[[:space:]]+)*(class|interface|trait|enum)[[:space:]]+('
		. implode('|', array_keys($names)) . ')([^[:alnum:]_]|$)') . ' ' . escapeshellarg($site), $paths, $rc);
	if ($rc !== 0) { throw new RuntimeException('the classes of the checked files could not be looked up (grep exit ' . $rc . ')'); }
	$checked = array_fill_keys($rels, true);
	$in = array(); // class name => the files that define it, those not checked first
	foreach ($paths as $path) {
		$rel = substr($path, strlen($site) + 1);
		foreach (undefvar_classes_in((string)file_get_contents($path)) as $name) {
			if (!isset($names[$name])) { continue; }
			$in[$name] = $in[$name] ?? array();
			if (isset($checked[$rel])) { $in[$name][] = $rel; } else { array_unshift($in[$name], $rel); }
		}
	}
	$rename = array(); // file => class name => the name it gets
	foreach ($in as $name => $files) {
		foreach (array_slice($files, 1) as $rel) {
			if (isset($checked[$rel])) { $rename[$rel][$name] = $name . '_' . substr(md5($rel), 0, 8); }
		}
	}
	foreach ($rename as $rel => $to) {
		$out = '';
		foreach (token_get_all((string)file_get_contents($site . '/' . $rel)) as $tok) {
			$out .= !is_array($tok) ? $tok : ($tok[0] === T_STRING ? ($to[strtolower($tok[1])] ?? $tok[1]) : $tok[1]);
		}
		if (file_put_contents($site . '/' . $rel, $out) === false) { throw new RuntimeException('could not write ' . $rel . ' for Psalm'); }
	}
}

/**
 * Make $site the code Psalm reads: the PHP files of $class_dirs as they stand
 * in the tree at $repo_root, its Composer files and packages, and over those
 * each of $files and $around (repo-relative path => the file whose text stands
 * there). The unresolvable includes of $files are stripped, and a trait one of
 * them defines is given a class that uses it. Nothing else stays from an earlier
 * run.
 */
function undefvar_lay_site(string $site, string $repo_root, array $class_dirs, array $files, array $around = array()): void {
	$web = $repo_root . '/public_html';
	if (!is_dir($site . '/public_html') && !@mkdir($site . '/public_html', 0770, true)) {
		throw new RuntimeException('could not create ' . $site . '/public_html');
	}
	// Compared by content, since an edit can keep a file's size and time. The
	// /./ is where rsync's -R starts the path it recreates.
	$from = '';
	foreach ($class_dirs as $dir) { $from .= ' ' . escapeshellarg($repo_root . '/./' . $dir); }
	exec('rsync -rLtR --checksum --delete --prune-empty-dirs --include=' . escapeshellarg('*/') . ' --include=' . escapeshellarg('*.php')
		. ' --exclude=' . escapeshellarg('*') . $from . ' ' . escapeshellarg($site . '/') . ' 2>&1', $said, $rc);
	if ($rc !== 0 && $rc !== 24) { // 24: a file went away while it was read
		throw new RuntimeException('the class folders could not be copied (rsync exit ' . $rc . '): ' . implode(' ', array_slice($said, 0, 3)));
	}

	// Psalm finds the packages' classes through composer.json's vendor-dir.
	$vendor = realpath($repo_root . '/vendor');
	if ($vendor === false || !is_file($vendor . '/autoload.php')) {
		throw new RuntimeException('no Composer packages at ' . $repo_root . '/vendor; their classes would be unknown to Psalm');
	}
	if (@readlink($site . '/vendor') !== $vendor) {
		@unlink($site . '/vendor');
		if (!symlink($vendor, $site . '/vendor')) { throw new RuntimeException('could not link ' . $site . '/vendor'); }
	}
	foreach (array('composer.json', 'composer.lock') as $name) {
		if (!copy($web . '/' . $name, $site . '/public_html/' . $name)) { throw new RuntimeException('could not copy ' . $name); }
	}

	foreach ($files + $around as $rel => $source) {
		$to = $site . '/' . $rel;
		if (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0770, true)) { throw new RuntimeException('could not create ' . dirname($to)); }
		$text = file_get_contents((string)$source);
		if ($text !== false && isset($files[$rel])) { $text = undefvar_use_traits(undefvar_strip_dynamic_includes($text)); }
		if ($text === false || file_put_contents($to, $text) === false) {
			throw new RuntimeException('could not copy ' . $rel . ' for Psalm');
		}
	}

	// A file an earlier run checked, in no class folder and not checked now.
	$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS));
	foreach ($walk as $path => $info) {
		$rel = substr((string)$path, strlen($site) + 1);
		if (substr($rel, -4) !== '.php' || $info->isLink() || isset($files[$rel]) || isset($around[$rel])) { continue; }
		foreach ($class_dirs as $dir) {
			if (strpos($rel, $dir . '/') === 0) { continue 2; }
		}
		unlink((string)$path);
	}
	undefvar_name_twins_apart($site, array_map('strval', array_keys($files)));
}

/**
 * Check $files (each repo-relative path => the file whose text is checked as
 * standing there; normally the file itself) and return the findings, each
 * array('file', 'line', 'type', 'variable', 'message'), 'file' being the path.
 * Throws when Psalm could not run. $work is a directory this call may fill;
 * $cache keeps Psalm's cache between runs: give the same two every time, and
 * let one run at a time have them. Classes resolve from the tree at $repo_root.
 * $around are files, given as $files are, that stand in the tree as they are and
 * are not checked (a test's planted class).
 */
function undefvar_check(array $files, string $repo_root, string $work, string $cache, array $around = array()): array {
	if (!$files) { return array(); }
	$bin = undefvar_psalm_bin();
	if ($bin === null) { throw new RuntimeException('Psalm is not installed (set JOINERY_PSALM, or install it under ~/tools/psalm)'); }

	$site = $work . '/site';
	$class_dirs = undefvar_class_dirs($repo_root);
	// The API's own functions, api_error() above all: it never returns, and a
	// catch block that ends in it leaves nothing unset. Unknown to Psalm, the
	// call would count as one that returns. Named beside the checked files,
	// since Psalm makes a function global only from one of those; its own
	// findings are dropped.
	$api = 'public_html/api/apiv1.php';
	$with = $around;
	if (!isset($files[$api]) && is_file($repo_root . '/' . $api)) { $with[$api] = $repo_root . '/' . $api; }
	undefvar_lay_site($site, $repo_root, $class_dirs, $files, $with);
	$site = (string)realpath($site);

	$named = array(); // path in the copy => repo-relative path
	foreach (array_keys($files) as $rel) { $named[$site . '/' . $rel] = (string)$rel; }
	$args = '';
	foreach (array_keys($named) as $path) { $args .= ' ' . escapeshellarg($path); }
	if (isset($with[$api])) { $args .= ' ' . escapeshellarg($site . '/' . $api); }

	// Nothing here may depend on the files checked: another text is another
	// cache, and Psalm starts from nothing.
	$x = function ($s) { return htmlspecialchars($s, ENT_QUOTES | ENT_XML1); };
	$xml = '<?xml version="1.0"?>' . "\n"
		. '<psalm errorLevel="1" findUnusedCode="false" findUnusedBaselineEntry="false" phpVersion="8.5"'
		. ' allFunctionsGlobal="true" resolveFromConfigFile="false" cacheDirectory="' . $x($cache) . '">' . "\n"
		. '<projectFiles><directory name="' . $x($site) . '"/></projectFiles>' . "\n<extraFiles>\n";
	foreach ($class_dirs as $dir) {
		if (is_dir($site . '/' . $dir)) { $xml .= '<directory name="' . $x($site . '/' . $dir) . '"/>' . "\n"; }
	}
	$xml .= "</extraFiles>\n</psalm>\n";
	file_put_contents($work . '/psalm.xml', $xml);

	$psalm = 'nice ' . escapeshellarg($bin) . ' -c ' . escapeshellarg($work . '/psalm.xml') . ' --root=' . escapeshellarg($site . '/public_html');
	// The whole cache goes, never a part, since its folders refer to each other.
	$clear = $psalm . ' --clear-global-cache 2>&1';
	if (undefvar_cache_bytes($cache) > UNDEFVAR_CACHE_LIMIT_BYTES) { exec($clear); }

	$report = $work . '/report.json';
	@unlink($report);
	$cap = undefvar_memory_cap();
	// One process: with a cache to go by, a second takes longer to start and to
	// hand its share over than it saves, and as much memory again.
	$cmd = $cap . $psalm . ' --threads=1 --scan-threads=1 --no-progress --monochrome --output-format=json --report=' . escapeshellarg($report)
		. $args . ' 2>&1; exit $?';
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
			exec($clear);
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

	return undefvar_findings($issues, function ($path) use ($named) { return $named[$path] ?? null; });
}

/** What RouteHelper leaves in scope for every page it includes. */
const UNDEFVAR_OF_A_ROUTE = array('$is_valid_page', '$params');
/** What ComponentRenderer sets for a component's template. */
const UNDEFVAR_OF_A_COMPONENT = array('$component_config', '$component_data', '$component', '$component_type_record', '$component_slug',
	'$container_class', '$container_style', '$max_height_style');

/**
 * Is $variable one that whatever includes $file sets for it? A file in an includes/
 * folder is part of a page, and what that page has set is unknown here: any name
 * is given to it. Other names the router's function happens to hold ($settings) are
 * its own, and a page that reads one breaks when it is opened another way.
 */
function undefvar_given(string $file, string $variable): bool {
	return strpos($file, '/includes/') !== false
		|| in_array($variable, UNDEFVAR_OF_A_ROUTE, true)
		|| (strpos($file, '/views/components/') !== false && in_array($variable, UNDEFVAR_OF_A_COMPONENT, true));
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
	$keep = array('UndefinedVariable', 'PossiblyUndefinedVariable', 'PossiblyUndefinedGlobalVariable', 'UndefinedGlobalVariable');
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
		if ($type === 'UndefinedGlobalVariable' && undefvar_given($file, $variable)) { continue; }
		$findings[] = array('file' => $file, 'line' => $line, 'type' => $type, 'variable' => $variable, 'message' => $message);
	}
	usort($findings, function ($a, $b) { return array($a['file'], $a['line']) <=> array($b['file'], $b['line']); });
	return $findings;
}
