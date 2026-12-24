<?php
/**
 * The coverage map and the --changed selection — how the runner knows which
 * suites a change can reach.
 *
 * A PHP suite reaches code by LOADING it, so its result contract carries the
 * repo files its process included (harness_loaded_repo_files()). The runner
 * folds those into one JSON map, refreshed every time a suite runs. A suite
 * that reaches files without loading them — data it reads, scripts it runs, a
 * shell gate's whole subject — declares them with a `covers:` header of
 * repo-relative globs. A shell gate reaches the files its code names as well
 * (coverage_gate_names()). Selection then intersects a change (git status) with
 * each suite's recorded reach; a suite the map has never seen simply runs.
 *
 * A suite run with the function trace on (tests/lib/function_trace.php, the
 * runner turns it on when xhprof is loaded) also reports the functions its
 * process ran. When a changed PHP file differs only inside function bodies
 * (coverage_function_change()), a suite that loaded it is selected only if it
 * ran one of the changed functions. Anything else about a file changing —
 * constants, properties, top-level code, a method added, removed or
 * re-signed — selects every suite that loaded it, as a file.
 *
 * Everything here is pure except the map I/O and the git readers, so
 * tests/unit/changed_selection_test.php exercises the selection logic with
 * fabricated maps and change lists.
 *
 * @version 1.12 - a shell gate is selected by every file its code names; a changed fixture selects the suites whose test code names it, not every suite of its folder;
 *                 a Cargo.lock that differs only in the version of a crate of our own is no change
 * @version 1.11 - each entry keeps what the suite's last passes took (everyday.php); a plugin's .md file selects no web suite
 * @version 1.10 - a web suite whose pages were traced (web_traced) is selected by what they ran, and by what
 *                 shows without being loaded (COVERAGE_SEEN_UNLOADED, files that are not PHP); an admin
 *                 page's @joinery-admin line is code, not a comment
 * @version 1.9 - a suite that reads the agent's source records which one it passed on, and another selects it
 * @version 1.8 - an edit to the harness selects by the functions it changed, and one to the runner by
 *                what loads it; only launch.php, function_trace.php and batches.php run everything;
 *                a shared fixture selects the suites whose test code names one
 * @version 1.7 - tests/lib/batches.php (who runs beside whom) changing runs the whole batch
 * @version 1.6 - a suite whose last run drove the web server (map entry `web`) selects as dev-web, declared or not
 * @version 1.5 - a shell gate that declares no covers: is selected by every change (it never said what it tests)
 * @version 1.4 - function-level reach: a suite records the functions it ran (xhprof), and a change
 *                inside function bodies selects only the suites that ran one of them
 *                (coverage_function_change(), the function sets under cache/test_fnsets/)
 * @version 1.3 - a PHP file whose change is only comments and layout selects nothing through what
 *                loads it: coverage_select() takes the set of such paths (coverage_code_unchanged())
 * @version 1.2 - tests/lib/gate.php (the lock, run records and reuse) is harness: a change runs everything
 * @version 1.1 - only the runner, the selection, the discovery and the harness run everything; a
 *                fixture library under tests/lib/ selects by reach like any other file
 * @version 1.0
 */

require_once(__DIR__ . '/private_copy.php'); // a run in a private copy shares the real tree's map
require_once(__DIR__ . '/everyday.php');     // what the map keeps of a suite's times, and what is done with them

/** How test code names the agent's source, a repository of its own that no list of files here can hold. */
const COVERAGE_AGENT_NAMED = '#JOINERY_AGENT_SOURCE|agent_source_path|AgentDistPublisher::(?:sourcePath|DEFAULT_SOURCE_PATH)|user1/joinery-agent#';
/** The function product code finds it with, as a function set spells it. */
const COVERAGE_AGENT_FOUND = 'agentdistpublisher::sourcepath';

/**
 * In place of a change by function: the change may show in a page that never loaded the file.
 * The file came or went, which a page that lists a folder sees, or its @joinery-admin line
 * changed, which is read before the page is loaded, and often is all that is.
 */
const COVERAGE_SEEN_UNLOADED = 'seen unloaded';

/** Where the map lives: beside class_map.php, per box, never committed. */
function coverage_map_path($root) {
	return dirname(private_copy_state_root($root)) . '/cache/test_coverage_map.json';
}

/** ['<repo-relative suite path>' => {name, recorded_at, files, covers}] */
function coverage_map_load($root) {
	$raw = @file_get_contents(coverage_map_path($root));
	$map = $raw === false ? null : json_decode($raw, true);
	return is_array($map) ? $map : array();
}

/** The check harness_finish() adds to a suite that could have touched the repository. */
const HARNESS_REPO_UNCHANGED = 'the real repository is as this test found it';

/**
 * Did this suite pass with every check of its own skipped? The harness adds a check
 * to some suites itself (the repository is unchanged), which says nothing about them.
 */
function coverage_checked_nothing(array $result) {
	if ($result['status'] !== 'pass' || ($result['stats']['skipped'] ?? 0) < 1) return false;
	foreach ($result['sections'] ?? array() as $section) {
		foreach ($section['checks'] ?? array() as $check) {
			if ($check['passed'] !== null && $check['label'] !== HARNESS_REPO_UNCHANGED) return false;
		}
	}
	return !empty($result['sections']) || $result['stats']['passed'] === 0;
}

/**
 * The passes on a worker database that checked less than the same test file did when
 * it last passed on the site's: [path => "31 checks, 33 on the site's database"].
 */
function coverage_checked_less(array $results, array $map, $root) {
	$less = array();
	foreach ($results as $r) {
		$was = $map['public_html/' . ltrim($r['path'] ?? '', '/')]['site_checks'] ?? null;
		if (empty($r['worker_database']) || ($r['status'] ?? '') !== 'pass' || !is_array($was) || $was[2] !== @md5_file($root . '/' . $r['path'])) continue;
		$now = array((int)$r['stats']['total'], (int)$r['stats']['skipped']);
		if ($now[0] < $was[0] || $now[1] > $was[1]) {
			$less[$r['path']] = $now[0] . ' checks' . ($now[1] ? ', ' . $now[1] . ' skipped' : '') . '; ' . $was[0] . ($was[1] ? ', ' . $was[1] . ' skipped' : '') . " on the site's database";
		}
	}
	return $less;
}

/**
 * The passes that skipped more than the same test file did at its fullest: [path =>
 * "19 checks, 1 skipped; 39 at its fullest"]. Something the suite needs has gone, and
 * its pass says less than it did. Asked of the results that are kept.
 */
function coverage_skipped_more(array $results, array $map, $root) {
	$more = array();
	foreach ($results as $r) {
		$was = $map['public_html/' . ltrim($r['path'] ?? '', '/')]['site_checks'] ?? null;
		if (($r['status'] ?? '') !== 'pass' || !is_array($was) || $was[2] !== @md5_file($root . '/' . $r['path'])) continue;
		$skipped = (int)($r['stats']['skipped'] ?? 0);
		if ($skipped > $was[1]) $more[$r['path']] = (int)$r['stats']['total'] . ' checks, ' . $skipped . ' skipped; ' . $was[0] . ($was[1] ? ', ' . $was[1] . ' skipped' : '') . ' at its fullest';
	}
	return $more;
}

/**
 * What to do about the suites coverage_checked_less() named: [the results without
 * theirs, the suites to run again, path => run a borrowed one came from]. A borrowed
 * result can be one of them, when the site's database has since shown the test to
 * check more, so the suites are found among all that are declared. One not found
 * keeps the result it has.
 */
function coverage_run_again(array $less, array $results, array $declared, $root) {
	$again = $keep = $from = array();
	foreach ($declared as $d) {
		$rel = harness_rel($d['path'], $root);
		if (isset($less[$rel])) $again[$rel] = $d;
	}
	foreach ($results as $r) {
		if (!isset($again[$r['path'] ?? ''])) $keep[] = $r;
		elseif (!empty($r['reused_from'])) $from[$r['path']] = $r['reused_from']['run_id'];
	}
	return array($keep, array_values($again), $from);
}

/** What a suite's header says about how it is run, as one short id. */
function coverage_header_id(array $meta) {
	$says = array();
	foreach (array('tier', 'env', 'needs', 'timeout', 'parallel', 'alone') as $k) $says[$k] = $meta[$k] ?? null;
	return substr(md5(json_encode($says)), 0, 12);
}

/**
 * Fold finished results into the map, atomically (temp + rename, the
 * class_map.php pattern). A result with no recorded files (a shell gate, a
 * crash, a timeout) never wipes a previous run's file list — files are the
 * suite's reach, and a crash says nothing about reach. $agent is gate_agent_id(),
 * kept with each suite that reads the agent's source and passed.
 */
function coverage_map_update(array $results, $root, $agent = null) {
	if (!$results) return;
	$dir = dirname(coverage_map_path($root));
	if (!is_dir($dir)) return; // no cache dir on this install — the map is an optimization
	$map = coverage_map_load($root);
	$now = gmdate('Y-m-d\TH:i:s\Z');
	foreach ($results as $r) {
		if (empty($r['path'])) continue;
		$key = 'public_html/' . ltrim($r['path'], '/');
		$entry = isset($map[$key]) && is_array($map[$key]) ? $map[$key] : array();
		$entry['name'] = $r['name'] ?? ($entry['name'] ?? '');
		$entry['recorded_at'] = $now;
		if (!empty($r['files'])) {
			$files = array_values($r['files']);
			$added = false;
			$set = (string)($r['functions_set'] ?? '');
			$web = !empty($r['web']); // drove the web server, declared or not
			// A run that skipped a check, or found empty tables, may have reached less
			// than the suite can: it adds to what is known and takes nothing away.
			if ((!empty($r['stats']['skipped']) || !empty($r['worker_database'])) && !empty($entry['files'])) {
				$added = true;
				$files = array_values(array_unique(array_merge($entry['files'], $files)));
				$both = array(coverage_fnset_get($root, $entry['functions_set'] ?? ''), coverage_fnset_get($root, $set));
				$set = $both[0] === null || $both[1] === null ? '' : coverage_fnset_put($root, array_keys($both[0] + $both[1]));
				$web = $web || !empty($entry['web']);
			}
			$entry['files'] = $files;
			// A set describes the files beside it: a run that reported files but
			// no set (no trace) leaves the suite file level until one does.
			if ($set !== '') $entry['functions_set'] = $set;
			else unset($entry['functions_set']);
			// Known in full only when each run whose files are in the list knew it.
			$traced = $web && (empty($r['web']) || !empty($r['web_traced'])) && (!$added || empty($entry['web']) || !empty($entry['web_traced']));
			if ($web) $entry['web'] = true;
			else unset($entry['web']);
			if ($traced) $entry['web_traced'] = true;
			else unset($entry['web_traced']);
		}
		if (($r['status'] ?? '') === 'pass' && empty($r['worker_database'])) {
			$checks = array((int)($r['stats']['total'] ?? 0), (int)($r['stats']['skipped'] ?? 0), (string)@md5_file($root . '/' . $r['path']));
			// Of one version of the test, the fullest pass is what it can check.
			$was = $entry['site_checks'] ?? null;
			if (is_array($was) && $was[2] === $checks[2]) { $checks[0] = max($checks[0], $was[0]); $checks[1] = min($checks[1], $was[1]); }
			$entry['site_checks'] = $checks;
		}
		// Which agent it passed on. One run from the real tree may have read that tree's.
		if (($r['status'] ?? '') === 'pass' && $agent !== null && empty($r['in_place'])) {
			if (coverage_reads_agent($key, $entry, $root)) $entry['agent'] = $agent;
			else unset($entry['agent']);
		}
		// What it takes, for the limits the everyday suites have (tests/lib/everyday.php). A run
		// that skipped more than the suite must took less for it, and says nothing.
		if (($r['status'] ?? '') === 'pass' && !empty($r['duration_ms']) && !coverage_checked_nothing($r)
				&& (int)($r['stats']['skipped'] ?? 0) <= (int)($entry['site_checks'][1] ?? PHP_INT_MAX)) {
			$entry['times'] = everyday_times_add($entry['times'] ?? null, (string)@md5_file($root . '/' . $r['path']), (int)$r['duration_ms']);
		}
		$entry['covers'] = array_values($r['covers'] ?? array());
		if (isset($r['header'])) $entry['header'] = $r['header'];
		$map[$key] = $entry;
	}
	$tmp = @tempnam($dir, 'coverage-');
	if ($tmp === false) return;
	if (@file_put_contents($tmp, json_encode($map)) !== false) {
		@rename($tmp, coverage_map_path($root));
		@chmod(coverage_map_path($root), 0666);
	} else {
		@unlink($tmp);
	}
}

/**
 * The changed set: repo-relative paths from git status (staged, unstaged,
 * untracked), plus `git diff --name-only <ref>` when a ref is given. Returns
 * null when git is unusable here — the caller refuses rather than guessing.
 */
function coverage_changed_files($repo_root, $ref = '') {
	$git = 'git -C ' . escapeshellarg($repo_root);
	exec($git . ' rev-parse --is-inside-work-tree 2>/dev/null', $probe, $rc);
	if ($rc !== 0 || trim(implode('', $probe)) !== 'true') return null;
	$paths = array();
	exec($git . ' status --porcelain=v1 --untracked-files=all 2>/dev/null', $lines, $rc);
	if ($rc !== 0) return null;
	foreach ($lines as $line) {
		$p = substr($line, 3);
		// A rename is "old -> new"; both sides are changes.
		if (strpos($p, ' -> ') !== false) {
			list($a, $b) = explode(' -> ', $p, 2);
			$paths[] = trim($a, '" ');
			$paths[] = trim($b, '" ');
		} else {
			$paths[] = trim($p, '" ');
		}
	}
	if ($ref !== '') {
		// Both sides of a rename are changes here too.
		exec($git . ' diff --no-renames --name-only ' . escapeshellarg($ref) . ' 2>/dev/null', $dlines, $rc);
		if ($rc !== 0) return null; // a bad ref must refuse, not silently narrow
		foreach ($dlines as $p) { $paths[] = trim($p); }
	}
	return array_values(array_unique(array_filter($paths, 'strlen')));
}

/**
 * Is this token a comment the site reads? An admin page's `@joinery-admin` line says who may
 * open it (AccessDeclarations::pageHeader()).
 */
function coverage_comment_is_read($token) {
	return is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) && strpos($token[1], '@joinery-admin') !== false;
}

/**
 * The code of a PHP source with its comments and layout taken out: a hash of
 * its token stream minus comments, doc comments and whitespace. Two sources
 * with the same hash run the same way, so a change between them is prose.
 * Null for anything that is not PHP.
 */
function coverage_php_code_hash($src) {
	if (!is_string($src) || (strpos($src, '<?php') === false && strpos($src, '<?=') === false)) return null;
	$out = array();
	foreach (token_get_all($src) as $t) {
		if (!is_array($t)) { $out[] = $t; continue; }
		if ($t[0] === T_WHITESPACE || (($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) && !coverage_comment_is_read($t))) continue;
		// An open or close tag's own trailing whitespace is layout too.
		$out[] = ($t[0] === T_OPEN_TAG || $t[0] === T_CLOSE_TAG) ? token_name($t[0]) : $t[0] . ':' . $t[1];
	}
	return sha1(serialize($out));
}

/**
 * Read objects out of git in one process: $specs are anything `git cat-file`
 * names (a blob id, "<tree-ish>:<path>"). Returns [spec => content], with
 * null for one git does not have.
 */
function coverage_git_objects($repo_root, array $specs) {
	$out = array_fill_keys($specs, null);
	if (!$specs) return $out;
	$proc = proc_open(array('git', '-C', $repo_root, 'cat-file', '--batch'),
		array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($proc)) return $out;
	// One request, one answer: git never blocks on a full stdout while we write.
	foreach ($specs as $spec) {
		if (strpbrk($spec, "\r\n") !== false) continue;
		fwrite($pipes[0], $spec . "\n");
		fflush($pipes[0]);
		$head = fgets($pipes[1]);
		if ($head === false) break;
		// "<id> <type> <size>" then the object; "<spec> missing" has no body.
		if (!preg_match('/^[0-9a-f]{40,64} ([a-z]+) (\d+)$/', rtrim($head, "\n"), $m)) continue;
		$size = (int)$m[2];
		$body = '';
		while (strlen($body) < $size && ($chunk = fread($pipes[1], $size - strlen($body))) !== false && $chunk !== '') $body .= $chunk;
		fgets($pipes[1]); // the newline after the object
		if ($m[1] === 'blob') $out[$spec] = $body;
	}
	fclose($pipes[0]);
	fclose($pipes[1]);
	proc_close($proc);
	return $out;
}

/** Can two versions of this file differ in text and still be the same code? */
function coverage_hashes($path): bool {
	return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'php' || basename($path) === 'Cargo.lock';
}

/**
 * What a file's text comes to as code: a PHP file without its comments and
 * layout, a Cargo.lock without the versions of the crates it has from this
 * repository (a block with no source), which build nothing differently: that
 * crate's own Cargo.toml changes with it. Null when the text cannot be read.
 */
function coverage_source_hash($path, $src) {
	if (basename($path) !== 'Cargo.lock') return coverage_php_code_hash($src);
	$blocks = explode('[[package]]', (string)$src);
	foreach ($blocks as &$b) {
		if (!preg_match('/^source\s*=/m', $b) && preg_match('/^name\s*=/m', $b)) $b = preg_replace('/^version\s*=.*$/m', '', $b);
	}
	return md5(implode('[[package]]', $blocks));
}

/**
 * Which of $pairs changed only comments and layout: $pairs is
 * [path => [old content, new content]] (null where a side does not exist).
 * Returns [path => true]. Only PHP counts — a comment in anything else may
 * be what something reads.
 */
function coverage_code_unchanged(array $pairs) {
	$same = array();
	foreach ($pairs as $path => $p) {
		if (!coverage_hashes($path) || $p[0] === null || $p[1] === null) continue;
		$a = coverage_source_hash($path, $p[0]);
		if ($a !== null && $a === coverage_source_hash($path, $p[1])) $same[$path] = true;
	}
	return $same;
}

/**
 * The comment-only edits in a --changed set: each changed PHP file in the
 * working tree against HEAD (and against $ref too, when one is given — it
 * has to be prose against both to be prose). Returns [path => true].
 */
function coverage_changed_code_unchanged($repo_root, array $changed, $ref = '') {
	$php = array_values(array_filter($changed, 'coverage_hashes'));
	if (!$php) return array();
	$bases = $ref !== '' ? array('HEAD', $ref) : array('HEAD');
	$same = null;
	foreach ($bases as $base) {
		$specs = array();
		foreach ($php as $p) $specs[$p] = $base . ':' . $p;
		$objs = coverage_git_objects($repo_root, array_values($specs));
		$pairs = array();
		foreach ($specs as $p => $spec) {
			$now = @file_get_contents($repo_root . '/' . $p);
			$pairs[$p] = array($objs[$spec], $now === false ? null : $now);
		}
		$these = coverage_code_unchanged($pairs);
		$same = $same === null ? $these : array_intersect_key($same, $these);
	}
	return $same;
}

// ---------------------------------------------------------------------------
// Function-level reach
// ---------------------------------------------------------------------------

/**
 * Split a PHP source into what can change on its own and what cannot. Returns
 * null when it does not parse, else:
 *   'outside' => hash of everything that is not a function or method body:
 *                top-level code, class headers, constants, properties,
 *                attributes, closures at file scope, and every global
 *                function's signature;
 *   'methods' => [key => [signature hash, body hash]] for each method, where
 *                key is 'class::name' in lower case (a trait's or an
 *                anonymous class's methods are '*::name': the trace reports
 *                them under the class that uses them, so only the name can
 *                match);
 *   'functions' => [name => body hash] for each global function.
 * Comments and whitespace are never part of any hash. A closure, arrow
 * function or anonymous class inside a body belongs to that body.
 */
function coverage_php_regions($src) {
	try {
		$toks = token_get_all($src, TOKEN_PARSE);
	} catch (\Throwable $e) {
		return null;
	}
	$n = count($toks);
	$skip = array(T_COMMENT => 1, T_DOC_COMMENT => 1, T_WHITESPACE => 1);
	$tx = function ($t) {
		if (!is_array($t)) return $t;
		return ($t[0] === T_OPEN_TAG || $t[0] === T_CLOSE_TAG) ? token_name($t[0]) : $t[0] . ':' . $t[1];
	};
	$next = function ($i) use ($toks, $n, $skip) {
		for (; $i < $n; $i++) {
			if (!(is_array($toks[$i]) && isset($skip[$toks[$i][0]]))) return $i;
		}
		return $n;
	};
	$opens = function ($t) {
		return $t === '{' || (is_array($t) && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES));
	};
	$modifiers = array(T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL);
	if (defined('T_READONLY')) $modifiers[] = T_READONLY;
	$outside = array();
	$methods = array();
	$functions = array();
	$depth = 0;
	$classes = array();   // [key prefix, depth its body opened at]
	$pending = null;      // a class declaration seen, its body not yet opened
	$prev = null;         // the last significant token
	for ($i = 0; $i < $n; $i++) {
		$t = $toks[$i];
		if (is_array($t) && isset($skip[$t[0]])) continue;
		$id = is_array($t) ? $t[0] : null;
		if (in_array($id, array(T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM), true)
				&& !(is_array($prev) && $prev[0] === T_DOUBLE_COLON)) {
			$j = $next($i + 1);
			$named = is_array($toks[$j] ?? null) && $toks[$j][0] === T_STRING;
			$pending = ($id === T_TRAIT || !$named) ? '*' : strtolower($toks[$j][1]);
		}
		if ($opens($t)) {
			$depth++;
			if ($t === '{' && $pending !== null) { $classes[] = array($pending, $depth); $pending = null; }
		} elseif ($t === '}') {
			if ($classes && end($classes)[1] === $depth) array_pop($classes);
			$depth--;
		}
		// `use function Ns\f;` imports a name; it declares nothing.
		if ($id === T_FUNCTION && !(is_array($prev) && $prev[0] === T_USE)) {
			$j = $next($i + 1);
			if (($toks[$j] ?? null) === '&') $j = $next($j + 1);
			// A named function has its name here; a closure has '('.
			if (is_array($toks[$j] ?? null)) {
				$name = strtolower($toks[$j][1]);
				$in_class = $classes && end($classes)[1] === $depth;
				$sig = array();
				if ($in_class) {
					// The modifiers already went to outside; they are the signature's.
					while ($outside && preg_match('/^(\d+):/', end($outside), $mm) && in_array((int)$mm[1], $modifiers, true)) {
						array_unshift($sig, array_pop($outside));
					}
				}
				$k = $j;
				for ($paren = 0; $k < $n; $k++) {
					$u = $toks[$k];
					if ($u === '(') $paren++;
					elseif ($u === ')') $paren--;
					elseif ($paren === 0 && ($u === '{' || $u === ';')) break;
				}
				for ($m = $i; $m < $k; $m++) {
					if (!(is_array($toks[$m]) && isset($skip[$toks[$m][0]]))) $sig[] = $tx($toks[$m]);
				}
				$body = array();
				if (($toks[$k] ?? null) === '{') {
					for ($d = 0, $e = $k; $e < $n; $e++) {
						$u = $toks[$e];
						if ($opens($u)) $d++;
						elseif ($u === '}') $d--;
						if (!(is_array($u) && isset($skip[$u[0]]))) $body[] = $tx($u);
						if ($d === 0) break;
					}
					$i = $e;
				} else {
					$i = $k;   // an abstract or interface method: a signature only
				}
				if ($in_class) {
					$methods[end($classes)[0] . '::' . $name] = array(sha1(serialize($sig)), sha1(serialize($body)));
				} else {
					foreach ($sig as $st) $outside[] = $st;
					$outside[] = '{body}';
					$functions[$name] = sha1(serialize($body));
				}
				$prev = $toks[$i];
				continue;
			}
		}
		$outside[] = $tx($t);
		$prev = $t;
	}
	return array('outside' => sha1(serialize($outside)), 'methods' => $methods, 'functions' => $functions,
		'read' => array_column(array_filter($toks, 'coverage_comment_is_read'), 1));
}

/**
 * What a change to one PHP file means for the suites that loaded it. Null
 * means "the whole file": it was added or removed, does not parse, changed
 * outside its function bodies, or added, removed or re-signed a method. A
 * method can be found without being called — `method_exists($profile,
 * 'backupRow')` and its kind probe for optional hooks by name — so a method
 * appearing or disappearing is never local; a changed signature can break a
 * subclass at load time, in a suite that never calls it. Otherwise returns
 * [key => true] for the functions and methods whose bodies changed, keys as
 * coverage_php_regions() makes them.
 */
function coverage_function_change($old, $new) {
	if ($old === null || $new === null) return COVERAGE_SEEN_UNLOADED;
	return coverage_regions_change(coverage_php_regions($old), coverage_php_regions($new));
}

/** coverage_function_change() over two coverage_php_regions() results. */
function coverage_regions_change($a, $b) {
	if ($a !== null && $b !== null && $a['read'] !== $b['read']) return COVERAGE_SEEN_UNLOADED;
	if ($a === null || $b === null || $a['outside'] !== $b['outside']) return null;
	if (array_keys($a['methods']) != array_keys($b['methods'])) return null;
	$changed = array();
	foreach ($b['methods'] as $k => $h) {
		if ($a['methods'][$k][0] !== $h[0]) return null;
		if ($a['methods'][$k][1] !== $h[1]) $changed[$k] = true;
	}
	foreach ($b['functions'] as $k => $h) {
		if (($a['functions'][$k] ?? null) !== $h) $changed[$k] = true;
	}
	return $changed;
}

/**
 * A traced function name as a region key: lower case, namespace dropped
 * ('Ns\Cls::m' -> 'cls::m', 'Ns\f' -> 'f'). A short-name collision can only
 * widen a run.
 */
function coverage_function_key($name) {
	$name = strtolower($name);
	if (($p = strpos($name, '::')) !== false) {
		$cls = substr($name, 0, $p);
		if (($q = strrpos($cls, '\\')) !== false) $cls = substr($cls, $q + 1);
		return $cls . '::' . substr($name, $p + 2);
	}
	if (($q = strrpos($name, '\\')) !== false) $name = substr($name, $q + 1);
	return $name;
}

/**
 * Did a suite that ran $functions ([key => true]) run any of $changed (from
 * coverage_function_change())? Returns the first such key, or ''. A '*::m'
 * key matches a method of that name in any class.
 */
function coverage_ran_any(array $changed, array $functions) {
	$names = null;
	foreach ($changed as $k => $_) {
		if (strpos($k, '*::') === 0) {
			if ($names === null) {
				$names = array();
				foreach ($functions as $f => $__) {
					if (($p = strpos($f, '::')) !== false) $names[substr($f, $p + 2)] = true;
				}
			}
			if (isset($names[substr($k, 3)])) return $k;
		} elseif (isset($functions[$k])) {
			return $k;
		}
	}
	return '';
}

/** Where the function sets live: beside the coverage map, per box. */
function coverage_fnset_dir($root) {
	return dirname(private_copy_state_root($root)) . '/cache/test_fnsets';
}

/**
 * Store a suite's traced function names, keyed by content: sets repeat from
 * run to run, and a record line or map entry carries only the id. Returns
 * the id, or '' when it could not be stored (the result is then file level).
 */
function coverage_fnset_put($root, array $names) {
	$keys = array();
	foreach ($names as $nm) $keys[coverage_function_key((string)$nm)] = true;
	$keys = array_keys($keys);
	sort($keys);
	$json = json_encode($keys);
	$id = sha1($json);
	$dir = coverage_fnset_dir($root);
	if (!is_dir($dir) && !@mkdir($dir, 0777, true)) return '';
	$path = $dir . '/' . $id . '.json';
	if (is_file($path)) { @touch($path); return $id; }
	$tmp = @tempnam($dir, 'fnset-');
	if ($tmp === false) return '';
	if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $path)) { @unlink($tmp); return ''; }
	@chmod($path, 0666);
	return $id;
}

/** A stored set as [key => true], or null when it cannot be read. */
function coverage_fnset_get($root, $id) {
	static $cache = array();
	if (!is_string($id) || !preg_match('/^[0-9a-f]{40}$/', $id)) return null;
	if (!array_key_exists($id, $cache)) {
		$keys = json_decode((string)@file_get_contents(coverage_fnset_dir($root) . '/' . $id . '.json'), true);
		$cache[$id] = is_array($keys) ? array_fill_keys($keys, true) : null;
	}
	return $cache[$id];
}

/**
 * Sets older than $ttl seconds that the coverage map does not name go. A
 * record whose set is gone falls back to file level, never to a skip.
 */
function coverage_fnsets_prune($root, $ttl, array $keep = array()) {
	foreach (coverage_map_load($root) as $entry) {
		if (!empty($entry['functions_set'])) $keep[$entry['functions_set']] = true;
	}
	$cutoff = time() - $ttl;
	foreach (glob(coverage_fnset_dir($root) . '/*.json') ?: array() as $f) {
		if (isset($keep[basename($f, '.json')]) || @filemtime($f) >= $cutoff) continue;
		@unlink($f);
	}
}

/**
 * Give each map entry that needs it its function set ('functions'): only the
 * entries whose reach holds a file with a function-level change, since
 * reading every set costs more than the selection.
 */
function coverage_map_with_functions(array $map, array $fn_changes, $root) {
	$local = array_filter($fn_changes, 'is_array');
	if (!$local) return $map;
	foreach ($map as $k => $entry) {
		if (empty($entry['functions_set']) || empty($entry['files'])) continue;
		if (!array_intersect_key($local, array_flip($entry['files']))) continue;
		$set = coverage_fnset_get($root, $entry['functions_set']);
		if ($set !== null) $map[$k]['functions'] = $set;
	}
	return $map;
}

/**
 * The function-level changes in a --changed set: each changed PHP file whose
 * code differs, the working tree against HEAD (and against $ref too, when
 * given — local only if local against both). Returns [path => [key => true]
 * | null], null meaning the whole file.
 */
function coverage_changed_function_changes($repo_root, array $changed, array $code_unchanged, $ref = '') {
	$php = array();
	foreach ($changed as $p) {
		if (strtolower(pathinfo($p, PATHINFO_EXTENSION)) === 'php' && !isset($code_unchanged[$p])) $php[] = $p;
	}
	if (!$php) return array();
	$out = array();
	foreach ($ref !== '' ? array('HEAD', $ref) : array('HEAD') as $base) {
		$specs = array();
		foreach ($php as $p) $specs[$p] = $base . ':' . $p;
		$objs = coverage_git_objects($repo_root, array_values($specs));
		foreach ($specs as $p => $spec) {
			$had = array_key_exists($p, $out) ? $out[$p] : array();
			if ($had === COVERAGE_SEEN_UNLOADED) continue;
			$now = @file_get_contents($repo_root . '/' . $p);
			$ch = coverage_function_change($objs[$spec], $now === false ? null : $now);
			$out[$p] = $ch === COVERAGE_SEEN_UNLOADED ? $ch : ($ch === null || $had === null ? null : $had + $ch);
		}
	}
	return $out;
}

/**
 * Whether a shell gate's code names this file, by the file's own name and comments
 * apart. Two files of one name both count, and so does a stand-in the gate writes:
 * a run too many, where a missed one lends a pass the change may have ended. The
 * release number is left out: every release changes it, and the gates that name it
 * write one of their own; one that reads the real file says so in its covers.
 */
function coverage_gate_names($gate, $path): bool {
	static $code = array();
	$name = basename($path);
	if (strlen($name) < 6 || substr($name, -3) === '.md' || $path === 'public_html/VERSION') return false;
	$code[$gate] = $code[$gate] ?? preg_replace('/^\s*#.*$/m', '', (string)@file_get_contents(dirname(__DIR__, 3) . '/' . $gate));
	return strpos($code[$gate], $name) !== false
		&& preg_match('#(?<![A-Za-z0-9_.-])' . preg_quote($name, '#') . '(?![A-Za-z0-9_-])#', $code[$gate]) === 1;
}

/** Does one covers-glob match a repo path? ** crosses slashes, * does not. */
function coverage_glob_match($glob, $path) {
	$rx = preg_quote($glob, '#');
	$rx = str_replace('\\*\\*', '(?:.*)', $rx);
	$rx = str_replace('\\*', '[^/]*', $rx);
	$rx = str_replace('\\?', '[^/]', $rx);
	return (bool)preg_match('#^' . $rx . '(/.*)?$#', $path);
}

/**
 * Does this suite read the agent's source? $reach is its map entry or its result. Its
 * text says so, or a test file's it loads; or its process ran the code that finds it.
 */
function coverage_reads_agent($path, array $reach, $root) {
	$readers = coverage_agent_readers($root);
	if (isset($readers[$path]) || array_intersect_key(array_flip($reach['files'] ?? array()), $readers)) return true;
	return !empty($reach['functions_set']) && isset(coverage_fnset_get($root, $reach['functions_set'])[COVERAGE_AGENT_FOUND]);
}

/**
 * The suites whose last pass was on another agent than $agent (gate_agent_id()), as
 * [path => why]. The agent is a repository of its own, so no changed file here shows it.
 */
function coverage_select_agent(array $tests, array $map, $agent, $root) {
	$selected = array();
	foreach ($tests as $t) {
		$entry = $map[$t['path']] ?? null;
		if ($entry === null || ($agent !== null && ($entry['agent'] ?? null) === $agent)) continue;
		if (coverage_reads_agent($t['path'], $entry, $root)) $selected[$t['path']] = "reads the agent's source, and has not passed on this one";
	}
	return $selected;
}

/**
 * The test code that reads fixtures, and which: every file of the estate's tests
 * whose text writes a path into a fixtures/ folder, as [repo path => names], or
 * => true where the text does not say which (fixtures/$name, a list of the
 * folder). A name is what follows `fixtures/`, up to where the text stops
 * saying it, so `fixtures/mail_` stands for all that begin with it. A file that
 * names another one of these (a gate that starts a helper) reads what that one
 * does. A suite reads a fixture only through its own code or a test file it
 * loads, so one that is not here and loads nothing that is cannot depend on
 * one. The runner and its libraries and the harness read none.
 */
function coverage_fixture_readers($root) {
	return coverage_test_code($root)['fixtures'];
}

/** The test code that names the agent's source, found the same way. */
function coverage_agent_readers($root) {
	return coverage_test_code($root)['agent'];
}

/**
 * Is one of these files a reader of this fixture? $name is its path inside the
 * fixtures/ folder; $near whether it could be meant by a reader that does not say
 * which it reads: it is a shared one, or lies in the suite's own area.
 *
 * @param array $files repo path => anything: the suite and what it loaded
 * @param array $readers coverage_fixture_readers()
 */
function coverage_reads_fixture(string $name, bool $near, array $files, array $readers): bool {
	foreach (array_intersect_key($readers, $files) as $names) {
		if ($names === true) { if ($near) return true; continue; }
		foreach ($names as $n) if (strpos($name, $n) === 0) return true;
	}
	return false;
}

/**
 * The fixtures a text names: a list of names, true where it does not say which,
 * or none. The word in a sentence is no path.
 *
 * @return array|true
 */
function coverage_fixtures_named(string $text) {
	if (!preg_match_all('#(?<![A-Za-z0-9_])fixtures(?:/([A-Za-z0-9_.-]*)|(?=["\']))|(?<=/)fixtures(?![A-Za-z0-9_])#', $text, $m)) return array();
	$names = array_values(array_unique($m[1]));
	return in_array('', $names, true) ? true : $names;
}

/** Both sets, from one walk of the test code. */
function coverage_test_code($root) {
	static $found = array();
	if (isset($found[$root])) return $found[$root];
	$out = array('fixtures' => array(), 'agent' => array());
	$skip = array('harness.php', 'coverage.php', 'discovery.php', 'gate.php', 'batches.php', 'launch.php', 'private_copy.php');
	$says = array(); // repo path => the test files its text names, by their bare names
	foreach (array_merge(array($root . '/tests'), glob($root . '/plugins/*/tests', GLOB_ONLYDIR) ?: array()) as $dir) {
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
		foreach ($it as $f) {
			if (!in_array(strtolower($f->getExtension()), array('php', 'sh', 'js', 'mjs', 'py'), true)) continue;
			$rel = 'public_html/' . ltrim(substr($f->getPathname(), strlen($root)), '/');
			if ($rel === 'public_html/tests/run.php' || (strpos($rel, 'public_html/tests/lib/') === 0 && in_array($f->getFilename(), $skip, true))) continue;
			$text = (string)@file_get_contents($f->getPathname());
			if ($named = coverage_fixtures_named($text)) $out['fixtures'][$rel] = $named;
			if (preg_match_all('#[A-Za-z0-9_-]+\.(?:php|sh|js|mjs|py)\b#', $text, $m)) $says[$rel] = array_flip($m[0]);
			if (preg_match(COVERAGE_AGENT_NAMED, $text)) $out['agent'][$rel] = true;
		}
	}
	// Who names a reader reads what it does, however many hands it goes through.
	do {
		$before = $out['fixtures'];
		$by_name = array();
		foreach ($before as $rel => $names) {
			$b = basename($rel);
			$had = $by_name[$b] ?? array();
			$by_name[$b] = $names === true || $had === true ? true : array_merge($had, $names);
		}
		foreach ($says as $rel => $others) {
			foreach (array_intersect_key($by_name, $others) as $b => $names) {
				if ($b === basename($rel)) continue;
				$had = $out['fixtures'][$rel] ?? array();
				if ($had !== true) $out['fixtures'][$rel] = $names === true ? true : array_values(array_unique(array_merge($had, $names)));
			}
		}
	} while ($out['fixtures'] !== $before);
	return $found[$root] = $out;
}

/**
 * Pure selection. $tests: [{path (repo-relative, public_html/...), meta}];
 * $map: coverage_map_load(); $changed: repo-relative changed paths;
 * $code_unchanged: [path => true] for the changed PHP files whose change is
 * only comments and layout. Such a file selects nothing through the code that
 * loads or runs it (a suite's reach, the web server, the harness). It still
 * selects where its text is the subject: the suite's own file (its header is
 * a comment), a fixture, a `covers:` glob.
 * $fn_changes: [path => [key => true] | null] from coverage_function_change()
 * for changed PHP files. A loaded file whose change is function level selects
 * the suite only when its entry's 'functions' (a resolved set, see
 * coverage_map_with_functions()) holds one of the changed keys; a file with no
 * answer, a whole-file answer, or a suite with no set selects as a file.
 * COVERAGE_SEEN_UNLOADED as the answer selects every suite that asks for pages.
 * $fixture_readers: coverage_fixture_readers(), which test code names which
 * fixtures; null means unknown, and a shared fixture then selects every suite,
 * one in an area's own folder every suite of that area.
 * Returns ['run_all' => reason|'', 'selected' => [path => reason],
 *          'uncovered' => [path, ...]].
 */
function coverage_select($tests, $map, $changed, $code_unchanged = array(), $fn_changes = array(), $fixture_readers = null) {
	$core_dirs = array('public_html/includes/', 'public_html/data/', 'public_html/logic/',
		'public_html/views/', 'public_html/adm/', 'public_html/api/', 'public_html/ajax/',
		'public_html/theme/');
	// What every suite's result hangs on, and no suite's reach can show: how a
	// suite is started and read, the trace started before its first line, and
	// who runs beside whom. Everything else about the tests selects like any
	// other file. harness.php is in the recorded reach of every PHP suite, so
	// an edit inside its functions runs the suites that ran them, any other
	// edit runs them all, and no shell gate loads it. The rest of the runner
	// (options, selection, reuse, the lock, the summary) decides which suites
	// run and what is printed, never how one behaves: it selects the suites
	// that load it or name it in covers:.
	$everything = array('public_html/tests/lib/launch.php',
		'public_html/tests/lib/function_trace.php', 'public_html/tests/lib/batches.php');
	foreach ($changed as $c) {
		if (in_array($c, $everything, true) && !isset($code_unchanged[$c])) {
			return array('run_all' => 'how every suite is run changed (' . $c . ')',
				'selected' => array(), 'uncovered' => array());
		}
	}
	$selected = array();
	$matched_files = array(); // changed path => true, once anything reaches it
	foreach ($tests as $t) {
		$path = $t['path'];
		$meta = $t['meta'];
		$entry = $map[$path] ?? null;
		$reason = '';
		if ($entry === null) {
			$reason = 'never recorded here — unknown means run';
		} elseif (empty($meta['covers']) && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'sh') {
			// A shell gate's covers is its whole declaration; with none it has
			// said nothing about what it tests, so any change may be its subject.
			$reason = 'a shell gate with no covers: runs on every change';
		} elseif (isset($entry['header']) && $entry['header'] !== coverage_header_id($meta)) {
			// Its file may be untouched: the code that reads headers changed. No
			// shell gate loads that code, so nothing else would show it.
			$reason = 'its header reads differently: the way it is run changed';
		}
		$reach = $entry === null ? array() : array_flip($entry['files'] ?? array());
		$covers = array_merge($meta['covers'] ?? array(), $entry['covers'] ?? array());
		$is_web = in_array('dev-web', $meta['needs'] ?? array(), true) || !empty($entry['web']);
		$plugin_prefix = preg_match('#^(public_html/plugins/[^/]+/)#', $path, $pm) ? $pm[1] : '';
		foreach ($changed as $c) {
			$hit = '';
			if ($c === $path) {
				$hit = 'its own file changed';
			} elseif (isset($reach[$c]) && !isset($code_unchanged[$c])) {
				$matched_files[$c] = true; // reached, whether or not this suite ran the change
				$local = $fn_changes[$c] ?? null;
				if (!is_array($local) || !isset($entry['functions']) || !is_array($entry['functions'])) {
					$hit = 'loads ' . $c;
				} elseif (($ran = coverage_ran_any($local, $entry['functions'])) !== '') {
					$hit = 'runs ' . $ran . ' (' . $c . ')';
				}
			}
			if ($hit === '' && strpos($c, '/fixtures/') !== false) {
				$fx_parent = substr($c, 0, strpos($c, '/fixtures/') + 1);
				$near = $fx_parent === 'public_html/tests/' || strpos($path, $fx_parent) === 0;
				if ($fixture_readers === null ? $near : coverage_reads_fixture(substr($c, strlen($fx_parent) + strlen('fixtures/')), $near, array($path => true) + $reach, $fixture_readers)) {
					$hit = 'shares fixtures with ' . $c;
				}
			}
			if ($hit === '' && !(isset($code_unchanged[$c]) && basename($c) === 'Cargo.lock')) {
				foreach ($covers as $g) {
					if (coverage_glob_match($g, $c)) { $hit = 'covers ' . $c . ' (' . $g . ')'; break; }
				}
			}
			if ($hit === '' && substr($path, -3) === '.sh' && !isset($code_unchanged[$c]) && coverage_gate_names($path, $c)) {
				$hit = 'names ' . $c;
			}
			// A page may read a file that is not PHP, find one that came or went, and turn a
			// visitor away by a line of one it never loads. Where the pages' own reach is known,
			// any other file in none of it is one no page ran.
			$unloaded = substr($c, -4) !== '.php' || ($fn_changes[$c] ?? null) === COVERAGE_SEEN_UNLOADED;
			$maybe = '';
			if ($hit === '' && $is_web && ($unloaded || empty($entry['web_traced'])) && !isset($code_unchanged[$c])) {
				// A dev-web suite exercises Apache-side code its own process
				// never loads; a core or own-plugin change must run it.
				foreach ($core_dirs as $d) {
					if (strpos($c, $d) === 0) { $hit = 'drives the web server and core changed (' . $c . ')'; break; }
				}
				if ($hit === '' && $c === 'public_html/serve.php') $hit = 'drives the web server and serve.php changed';
				if ($hit === '' && $plugin_prefix !== '' && strpos($c, $plugin_prefix) === 0 && substr($c, -3) !== '.md') {
					$hit = 'drives the web server and its plugin changed (' . $c . ')';
				}
				// Outside those it may matter: the suite runs, and the file still counts as reached by none.
				if ($hit === '' && $unloaded && preg_match('#^public_html/(?!(plugins/[^/]+/)?(docs|specs|tests)/)(?!.*\.md$)#', $c)) {
					$maybe = 'drives the web server, and a page may read ' . $c . ' without loading it';
				}
			}
			if ($hit !== '') {
				$matched_files[$c] = true;
				if ($reason === '') $reason = $hit;
			} elseif ($reason === '') {
				$reason = $maybe;
			}
		}
		if ($reason !== '') $selected[$path] = $reason;
	}
	// Changed code nothing reaches is a coverage gap worth naming; prose is not.
	$uncovered = array();
	foreach ($changed as $c) {
		if (isset($matched_files[$c]) || isset($code_unchanged[$c])) continue;
		if (preg_match('#\.md$#', $c)) continue;
		if (strpos($c, 'public_html/specs/') === 0 || strpos($c, 'public_html/docs/') === 0
			|| strpos($c, 'docs/') === 0) continue;
		$uncovered[] = $c;
	}
	return array('run_all' => '', 'selected' => $selected, 'uncovered' => $uncovered);
}
