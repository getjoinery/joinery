<?php
/**
 * The gate: one test run at a time per box, a record of what each run tested,
 * and result reuse across runs.
 *
 * Several agents share one box and each runs the gate before checking in.
 * Nothing used to stop three of them from starting one in the same minute,
 * which is nine-plus PHP processes and three compilers on four cores: the box
 * went to a load of 10 to 12, every session became unresponsive, and on
 * 2026-10-05 it ran out of memory and lost every session. The overlap also
 * made the gate lie — most of the flaky reds on record happened only when two
 * runs overlapped.
 *
 * Four things live here, all used by tests/run.php and nothing else:
 *
 *   The lock. An exclusive flock() on {gate dir}/gate.lock, taken before a
 *   run's first suite and held until its last result. The kernel releases it
 *   when the holder dies, so a killed runner leaves no stale lock and no
 *   cleanup step. gate.holder.json beside it says who holds it; a reader
 *   checks the file against the lock before believing it.
 *
 *   The run record. {gate dir}/runs/{run_id}.json is written when a run
 *   starts — its tree id (the git tree of the working tree as it stood),
 *   tier, arguments, holder — and {run_id}.jsonl gains one line per result as
 *   it lands. A waiter reads the holder's .jsonl for progress; a later run
 *   reads every record for results it can reuse.
 *
 *   Reuse. A recorded result is valid for the current tree when the suite's
 *   reach is complete (the files its process loaded plus its covers globs),
 *   the result is a pass (a fail is re-proven first-hand: rerunning a red
 *   suite alone is how a flaky one is told from a real one), the debug
 *   environment and the installed PHP, PostgreSQL and Apache match, and none of the files that reach names differ
 *   between the record's tree and this one — one `git diff-tree` per record
 *   answers that for every suite at once. A PHP file whose difference is only
 *   comments and layout does not count against what loads it, and one whose
 *   difference is inside function bodies counts only against a suite whose
 *   recorded function set ran one of them. The decision reuses the --changed
 *   selection (coverage_select) so the two can never disagree about what a
 *   change reaches.
 *
 *   The test database. {gate dir}/test-db.lock, held shared by every run whose
 *   suites use the copy and exclusively while a run rebuilds it, so runs too
 *   small for the gate lock never rebuild it at once or under each other. It
 *   covers runs only. A suite started by hand holds the copy itself, as every
 *   process on it does (TestDatabaseHelper::hold()), and the rebuild waits for
 *   those too.
 *
 * The gate dir is {site root}/cache/tests. JOINERY_GATE_DIR relocates it when
 * the `debug` setting is on, which is how a test of the runner spawns runners
 * while the real gate is held; JOINERY_GATE_CUTOFF (same gating) lowers the
 * queue cutoff so such a test can exercise the wait.
 *
 * @version 2.2 - a pass is lent only under the same PHP, PostgreSQL and Apache (gate_software_id()); a record that
 *                ran slow suites keeps their results past a week, for the runs that take a slow pass of the last
 *                seven days; no pass is lent past a later fail on the same code, in a private copy or not
 * @version 2.1 - a web suite's reach is complete when a private copy's own server answered it
 * @version 2.0 - a pass of a suite that reads the agent's source is lent only on the same agent (gate_agent_id())
 * @version 1.9 - a shared fixture refuses only the suites whose test code names one (coverage_fixture_readers())
 * @version 1.8 - gate_test_db_hold(): one run at a time rebuilds the test database, and never under another run using it
 * @version 1.7 - gate_records_load() yields one record at a time: a box with two days of records held 1.9 GB per
 *                run, and three runs at once filled it
 * @version 1.6 - a result that drove the web server (`web`, recorded by the harness) is never reach-complete, as a dev-web one
 * @version 1.5 - a shell gate that declares no covers: is never reach-complete, so it is never borrowed
 * @version 1.4 - the tree id survives a cone directory the repository no longer has
 * @version 1.3 - the tree id survives an untracked path outside a sparse checkout's cone (the add names the cone)
 * @version 1.2 - a difference inside function bodies blocks reuse only for a suite that ran one of them
 * @version 1.1 - a comment-only difference in a PHP file does not block reuse through what loads it
 * @version 1.0 - lock, holder, run records, reuse (specs/gate_lock_and_shared_results.md)
 */

require_once(__DIR__ . '/discovery.php'); // harness_rel()
require_once(__DIR__ . '/coverage.php');  // coverage_select(): the reuse decision is the --changed selection

/** A run selecting at most this many suites runs at once, beside whatever
 *  holds the gate: a --only, a narrow --filter, a --changed that reaches
 *  little. Ten is a guess at "finishes in seconds"; tune it from the holder
 *  log, not from here. */
const GATE_QUEUE_CUTOFF = 10;
/** How often a waiting runner reports the holder's progress. */
const GATE_WAIT_PROGRESS_S = 30;
/** How long a run record is kept. Git prunes unreachable tree objects after
 *  two weeks, so every record's tree outlives the record. */
const GATE_RECORD_TTL_S = 172800;
/** How old a slow suite's pass may be when a run of everything takes it
 *  (--slow-weekly): each of them runs at least once a week, changed or not. */
const GATE_SLOW_PASS_S = 604800;
/** How long a record that ran slow suites is kept: past the age of the oldest pass
 *  a run may take, and short of the two weeks git keeps its tree. */
const GATE_SLOW_RECORD_TTL_S = 691200;
/** Exit code of --no-wait when the gate is held. */
const GATE_EXIT_HELD = 3;

/** Where the lock and the records live. Creates it when it can. */
function gate_dir($root, $debug_on) {
	$dir = dirname($root) . '/cache/tests';
	$env = getenv('JOINERY_GATE_DIR');
	if ($debug_on && is_string($env) && $env !== '') $dir = rtrim($env, '/');
	if (!is_dir($dir)) @mkdir($dir, 0755, true);
	if (!is_dir($dir . '/runs')) @mkdir($dir . '/runs', 0755, true);
	return $dir;
}

/** The queue cutoff: suites selected at or below it never wait for the gate. */
function gate_cutoff($debug_on) {
	$env = getenv('JOINERY_GATE_CUTOFF');
	if ($debug_on && is_string($env) && $env !== '' && ctype_digit($env)) return (int)$env;
	return GATE_QUEUE_CUTOFF;
}

// ---------------------------------------------------------------------------
// Who is running
// ---------------------------------------------------------------------------

/**
 * The Claude session this process runs under, when the environment says.
 * The `work` launcher's registry (outside the repository) maps a session id
 * to the name the owner knows it by; the id alone is the fallback.
 */
function gate_session_identity() {
	$id = getenv('CLAUDE_CODE_SESSION_ID');
	$out = array('session_id' => is_string($id) && $id !== '' ? $id : null, 'session_name' => null);
	if ($out['session_id'] === null) return $out;
	$home = getenv('HOME');
	if (!is_string($home) || $home === '') {
		$pw = function_exists('posix_getpwuid') ? @posix_getpwuid(posix_geteuid()) : null;
		$home = is_array($pw) ? ($pw['dir'] ?? '') : '';
	}
	$raw = $home !== '' ? @file_get_contents($home . '/.claude/work/sessions.json') : false;
	$reg = $raw === false ? null : json_decode($raw, true);
	if (is_array($reg)) {
		foreach ($reg as $name => $entry) {
			if (is_array($entry) && ($entry['session_id'] ?? '') === $out['session_id']) {
				$out['session_name'] = (string)$name;
				break;
			}
		}
	}
	return $out;
}

/** "public-html-41 (pid 1234)" / "session cc69936b (pid 1234)" / "pid 1234". */
function gate_holder_describe(array $h) {
	$pid = isset($h['pid']) ? 'pid ' . (int)$h['pid'] : 'pid ?';
	if (!empty($h['session_name'])) return $h['session_name'] . ' (' . $pid . ')';
	if (!empty($h['session_id'])) return 'session ' . substr($h['session_id'], 0, 8) . ' (' . $pid . ')';
	return $pid;
}

// ---------------------------------------------------------------------------
// The lock and the holder file
// ---------------------------------------------------------------------------

/** The lock file handle; the lock itself is taken with gate_try_lock(). */
function gate_lock_open($dir) {
	$fh = @fopen($dir . '/gate.lock', 'c');
	return $fh === false ? null : $fh;
}

/** Non-blocking exclusive lock. True when this process now holds the gate. */
function gate_try_lock($fh) {
	return $fh !== null && @flock($fh, LOCK_EX | LOCK_NB);
}

function gate_unlock($fh) {
	if ($fh !== null) { @flock($fh, LOCK_UN); @fclose($fh); }
}

/** Set for every process a run holding the test database starts: a runner a
 *  suite spawns uses the copy as it stands, and never waits for its parent. */
const GATE_TEST_DB_HELD_ENV = 'JOINERY_TEST_DB_HELD';

/**
 * Hold the test database for the rest of this run, rebuilt first when it is
 * behind live. A rebuild drops and replaces the copy, so it waits for the runs
 * using it, and looks again before it starts: the run it waited for may have
 * rebuilt it. The kernel releases the hold when the run ends, however it ends.
 *
 * @param string   $dir      gate_dir()
 * @param callable $in_sync  whether the copy matches live, read fresh
 * @param callable $rebuild  rebuilds it, and returns the line to report
 * @param callable $say      told once when this run has to wait
 * @param bool     $no_wait  give up instead of waiting: `held` then says why
 * @return array{fh:?resource, note:string, held:?string} keep fh until the run ends
 */
function gate_test_db_hold($dir, callable $in_sync, callable $rebuild, callable $say, $no_wait = false) {
	if ((string)getenv(GATE_TEST_DB_HELD_ENV) !== '') {
		return array('fh' => null, 'held' => null, 'note' => $in_sync() ? ''
			: 'test database is behind live - not refreshed, the run this one is part of is using it');
	}
	$fh = @fopen($dir . '/test-db.lock', 'c');
	if ($fh === false) $say("$dir/test-db.lock is not writable; using the test database without the lock.");
	$take = function ($mode, $why) use ($fh, $say, $no_wait) {
		if ($fh === false || @flock($fh, $mode | LOCK_NB)) return true;
		if ($no_wait) return false;
		$say('Waiting: ' . $why);
		return @flock($fh, $mode);
	};
	$why = 'another run is refreshing the test database.';
	if (!$take(LOCK_SH, $why)) return array('fh' => null, 'note' => '', 'held' => $why);
	$note = '';
	if (!$in_sync()) {
		if ($fh !== false) @flock($fh, LOCK_UN);
		$why = 'the test database is behind live, and another run is using it.';
		if (!$take(LOCK_EX, $why)) return array('fh' => null, 'note' => '', 'held' => $why);
		if (!$in_sync()) $note = $rebuild();
		if ($fh !== false) @flock($fh, LOCK_SH);
	}
	putenv(GATE_TEST_DB_HELD_ENV . '=1');
	return array('fh' => $fh === false ? null : $fh, 'note' => $note, 'held' => null);
}

/** Written the moment the lock is taken; removed when it is released. */
function gate_holder_write($dir, array $info) {
	$tmp = @tempnam($dir, 'holder-');
	if ($tmp === false) return;
	if (@file_put_contents($tmp, json_encode($info)) !== false) {
		@rename($tmp, $dir . '/gate.holder.json');
	} else {
		@unlink($tmp);
	}
}

function gate_holder_clear($dir) {
	@unlink($dir . '/gate.holder.json');
}

/**
 * The current holder, or null when nobody holds the gate. The file can
 * outlive a holder that was killed, so it is believed only while the lock
 * cannot be taken: a lock this probe CAN take is a lock nobody holds, and is
 * released at once.
 */
function gate_holder_read($dir) {
	$fh = gate_lock_open($dir);
	if ($fh === null) return null;
	if (@flock($fh, LOCK_EX | LOCK_NB)) { gate_unlock($fh); return null; }
	@fclose($fh);
	$raw = @file_get_contents($dir . '/gate.holder.json');
	$h = $raw === false ? null : json_decode($raw, true);
	if (!is_array($h)) return array('pid' => null, 'unknown' => true);
	$h['progress'] = gate_record_progress($dir, $h['run_id'] ?? '');
	return $h;
}

/** Results landed so far in a run: ['done' => n, 'failed' => n]. */
function gate_record_progress($dir, $run_id) {
	$out = array('done' => 0, 'failed' => 0);
	if ($run_id === '') return $out;
	$fh = @fopen($dir . '/runs/' . $run_id . '.jsonl', 'rb');
	if ($fh === false) return $out;
	while (($line = fgets($fh)) !== false) {
		if (trim($line) === '') continue;
		$out['done']++;
		if (strpos($line, '"status":"fail"') !== false) $out['failed']++;
	}
	fclose($fh);
	return $out;
}

/** "db --changed, 212/470 suites done, 0 failed, held 4m10s". */
function gate_holder_summary(array $h) {
	$args = trim(($h['tier'] ?? '') . ' ' . implode(' ', $h['args'] ?? array()));
	$p = $h['progress'] ?? array('done' => 0, 'failed' => 0);
	$held = isset($h['started_ts']) ? gate_fmt_duration(time() - (int)$h['started_ts']) : '?';
	return $args . ', ' . (int)$p['done'] . '/' . (int)($h['selected'] ?? 0) . ' suites done, '
		. (int)$p['failed'] . ' failed, held ' . $held;
}

function gate_fmt_duration($s) {
	$s = max(0, (int)$s);
	return $s >= 60 ? intdiv($s, 60) . 'm' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT) . 's' : $s . 's';
}

// ---------------------------------------------------------------------------
// The tree id: what this run tests
// ---------------------------------------------------------------------------

/**
 * The git tree id of the working tree as it stands: every tracked and
 * untracked, non-ignored file under the repository root. Made with `git add
 * -A` into a temporary copy of the index and `git write-tree`, so the shared
 * index and any per-session prepared-commit index are never touched; copying
 * the index first means only changed files are re-hashed (about 0.1 s warm).
 * The tree object stays in the repository, unreachable, which is what lets a
 * later run diff against it.
 *
 * Null when there is no repository here, when the repository's top level is
 * not the site root (reach paths are site-relative, so the diff would not
 * line up), or when git fails — and null means "no reuse", never a guess.
 */
function gate_tree_id($site_root) {
	$git = 'git -C ' . escapeshellarg($site_root);
	exec($git . ' rev-parse --show-toplevel 2>/dev/null', $top, $rc);
	if ($rc !== 0 || realpath(trim(implode('', $top))) !== realpath($site_root)) return null;
	exec($git . ' rev-parse --git-dir 2>/dev/null', $gd, $rc);
	if ($rc !== 0) return null;
	$git_dir = trim(implode('', $gd));
	if ($git_dir[0] !== '/') $git_dir = $site_root . '/' . $git_dir;
	$tmp = @tempnam(sys_get_temp_dir(), 'joinery-gate-index-');
	if ($tmp === false) return null;
	if (is_file($git_dir . '/index') && !@copy($git_dir . '/index', $tmp)) { @unlink($tmp); return null; }
	$env = 'GIT_INDEX_FILE=' . escapeshellarg($tmp) . ' ';
	// In a sparse checkout, `add -A` exits 1 whenever an untracked path sits
	// outside the cone (a build's output at the repository root), though it
	// staged everything inside it. Naming the cone (its directories, and the
	// top-level files cone mode always includes) stages the same tree cleanly.
	// A cone entry a/b also includes the files directly in a/, so each parent
	// is named by a one-level glob. Pattern-mode sparse checkouts list
	// patterns, not directories, and are not handled: no tree id.
	$pathspec = '';
	exec($git . ' config --bool core.sparseCheckout 2>/dev/null', $sp);
	if (trim(implode('', $sp)) === 'true') {
		exec($git . ' config --bool core.sparseCheckoutCone 2>/dev/null', $cm);
		if (trim(implode('', $cm)) !== 'true') return gate_tree_id_unlink($tmp);
		exec($git . ' sparse-checkout list 2>/dev/null', $cone, $rc0);
		if ($rc0 !== 0 || !$cone) return gate_tree_id_unlink($tmp);
		$specs = array(':(top,glob)*' => true);
		foreach ($cone as $dir) {
			$dir = trim($dir, " \t/");
			if ($dir === '') continue;
			// A cone directory with nothing on disk and nothing in the index
			// (one the repository has since dropped) matches no file, and a
			// pathspec matching nothing makes the add fail outright.
			if (!file_exists($site_root . '/' . $dir)) {
				$tracked = array();
				exec($env . $git . ' ls-files -- ' . escapeshellarg(':(top)' . $dir) . ' 2>/dev/null', $tracked);
				if (!$tracked) continue;
			}
			$specs[':(top)' . $dir] = true;
			for ($up = dirname($dir); $up !== '.' && $up !== '/' && $up !== ''; $up = dirname($up)) {
				$specs[':(top,glob)' . $up . '/*'] = true;
			}
		}
		$pathspec = ' --';
		foreach (array_keys($specs) as $spec) $pathspec .= ' ' . escapeshellarg($spec);
	}
	exec($env . $git . ' add -A' . $pathspec . ' 2>/dev/null', $o1, $rc1);
	exec($env . $git . ' write-tree 2>/dev/null', $o2, $rc2);
	@unlink($tmp);
	$tree = trim(implode('', $o2));
	if ($rc1 !== 0 || $rc2 !== 0 || !preg_match('/^[0-9a-f]{40,64}$/', $tree)) return null;
	return $tree;
}

/**
 * Which agent the suites of this run read: the tree id of its source as it stands,
 * 'none' on a box without it, or null when git cannot say, which no pass matches.
 */
function gate_agent_id($source) {
	return is_dir($source) ? gate_tree_id($source) : 'none';
}

/**
 * The PHP, PostgreSQL and Apache installed here, as one id: a change to one can
 * break a test whose files are what they were. Ubuntu's own package versions, since
 * a security fix changes no version the programs report. Without dpkg, PHP's own.
 */
function gate_software_id(): string {
	exec("dpkg-query -W -f '\${Package} \${Version}\n' 'php[0-9]*' 'libapache2-mod-php*' 'postgresql*' 'apache2*' 2>/dev/null", $lines);
	$lines = preg_grep('/ \S/', $lines);
	sort($lines);
	return md5(PHP_VERSION . "\n" . implode("\n", $lines));
}

function gate_tree_id_unlink($tmp) {
	@unlink($tmp);
	return null;
}

/**
 * Site-relative paths that differ between two trees, or null when git cannot
 * say (a tree that no longer exists). Null means "not reusable".
 * $code_unchanged receives [path => true] for the PHP files among them whose
 * difference is only comments and layout (coverage_code_unchanged()), and
 * $fn_changes [path => [key => true] | null] for the other changed PHP files:
 * the function bodies that changed, null for the whole file, or
 * COVERAGE_SEEN_UNLOADED (coverage_function_change()).
 */
function gate_changed_between($site_root, $tree_a, $tree_b, &$code_unchanged = null, &$fn_changes = null) {
	$code_unchanged = array();
	$fn_changes = array();
	if ($tree_a === $tree_b) return array();
	$proc = proc_open(array('git', '-C', $site_root, 'diff-tree', '-r', '-z', $tree_a, $tree_b),
		array(1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($proc)) return null;
	$raw = stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	if (proc_close($proc) !== 0) return null;
	// -z raw: ":<mode> <mode> <old id> <new id> <status>\0<path>\0" per file.
	$parts = explode("\0", (string)$raw);
	$paths = array();
	$blobs = array(); // path => [old id, new id]
	for ($i = 0; $i + 1 < count($parts); $i += 2) {
		$f = preg_split('/\s+/', ltrim($parts[$i], ":\n"));
		$path = $parts[$i + 1];
		if ($path === '') continue;
		$paths[] = $path;
		if (count($f) >= 4 && coverage_hashes($path)) $blobs[$path] = array($f[2], $f[3]);
	}
	gate_blob_changes($site_root, $blobs, $code_unchanged, $fn_changes);
	return $paths;
}

/**
 * What each changed PHP file's difference is, for [path => [old blob id, new
 * blob id]]: comment-only ($code_unchanged), or the function bodies it
 * changed ($fn_changes, null for the whole file). Each blob is read and split
 * once per process, and only its hashes are kept — a reuse plan diffs many
 * records whose changes share most of their blobs.
 */
function gate_blob_changes($site_root, array $blobs, &$code_unchanged, &$fn_changes) {
	static $seen = array(); // blob id => [code hash, regions] (nulls: absent or unparsable; a lock file has no regions)
	$code_unchanged = array();
	$fn_changes = array();
	$need = array(); // blob id => the path it stands at
	foreach ($blobs as $path => $ids) {
		foreach ($ids as $id) {
			if (!preg_match('/^0+$/', $id) && !array_key_exists($id, $seen)) $need[$id] = $path;
		}
	}
	if ($need) {
		foreach (coverage_git_objects($site_root, array_keys($need)) as $id => $src) {
			$seen[$id] = $src === null ? array(null, null)
				: array(coverage_source_hash($need[$id], $src), basename($need[$id]) === 'Cargo.lock' ? null : coverage_php_regions($src));
		}
	}
	foreach ($blobs as $path => $ids) {
		$a = $seen[$ids[0]] ?? array(null, null);
		$b = $seen[$ids[1]] ?? array(null, null);
		if ($a[0] !== null && $a[0] === $b[0]) { $code_unchanged[$path] = true; continue; }
		if (basename($path) === 'Cargo.lock') continue;
		$fn_changes[$path] = preg_grep('/^0+$/', $ids) ? COVERAGE_SEEN_UNLOADED : coverage_regions_change($a[1], $b[1]);
	}
}

// ---------------------------------------------------------------------------
// Run records
// ---------------------------------------------------------------------------

/** Start a record. Returns the run id. */
function gate_record_start($dir, array $run) {
	$id = gmdate('Ymd\THis\Z') . '-' . (int)($run['pid'] ?? getmypid());
	$run['run_id'] = $id;
	$run['finished'] = null;
	@file_put_contents($dir . '/runs/' . $id . '.json', json_encode($run));
	@file_put_contents($dir . '/runs/' . $id . '.jsonl', '');
	return $id;
}

/** One result, as it lands. Append-only, one line, so a reader mid-write
 *  sees whole lines or nothing. */
function gate_record_append($dir, $id, array $result) {
	@file_put_contents($dir . '/runs/' . $id . '.jsonl', json_encode($result) . "\n", FILE_APPEND | LOCK_EX);
}

/** Rewrite the .json with the aggregate. */
function gate_record_finish($dir, $id, array $extra) {
	$path = $dir . '/runs/' . $id . '.json';
	$raw = @file_get_contents($path);
	$run = $raw === false ? array() : json_decode($raw, true);
	if (!is_array($run)) $run = array();
	$run = array_merge($run, $extra);
	$run['finished'] = gmdate('Y-m-d\TH:i:s\Z');
	@file_put_contents($path, json_encode($run));
}

/**
 * Every record on the box, newest first, each with its results keyed by
 * suite path (repo-relative under public_html, as the result carries it).
 * Includes an unfinished record — a run in progress, or one that was killed —
 * because the results that landed are as good as any.
 *
 * Yields them one at a time, each read only when it is asked for: the records
 * of two days come to over a gigabyte, and the plan stops at the first few.
 */
function gate_records_load($dir, $except_id = '', $max_age_s = GATE_RECORD_TTL_S): Generator {
	$files = glob($dir . '/runs/*.json') ?: array();
	rsort($files, SORT_STRING);
	$oldest = gmdate('Ymd\THis\Z', time() - $max_age_s); // an id begins with when its run did
	foreach ($files as $f) {
		$id = basename($f, '.json');
		if ($id === $except_id || strcmp($id, $oldest) < 0) continue;
		$run = json_decode((string)@file_get_contents($f), true);
		if (!is_array($run) || empty($run['tree'])) continue;
		$run['run_id'] = $id;
		$run['results'] = array();
		$fh = @fopen($dir . '/runs/' . $id . '.jsonl', 'rb');
		if ($fh !== false) {
			while (($line = fgets($fh)) !== false) {
				$r = json_decode($line, true);
				// A borrowed result points at the run that produced it; the
				// record holds what THIS run ran.
				if (!is_array($r) || empty($r['path']) || !empty($r['reused_from'])) continue;
				$run['results'][$r['path']] = $r;
			}
			fclose($fh);
		}
		yield $run;
	}
}

/** Records older than the TTL go, .json and .jsonl together. */
function gate_prune($dir) {
	foreach (glob($dir . '/runs/*.json') ?: array() as $f) {
		$age = time() - ($then = (int)@filemtime($f));
		if ($age <= GATE_RECORD_TTL_S) continue;
		$lines = substr($f, 0, -5) . '.jsonl';
		$run = $age <= GATE_SLOW_RECORD_TTL_S ? json_decode((string)@file_get_contents($f), true) : null;
		if (empty($run['slow_ran'])) {
			@unlink($f);
			@unlink($lines);
			continue;
		}
		if (!empty($run['slow_only'])) continue;
		$keep = '';
		foreach (@file($lines) ?: array() as $line) {
			$path = json_decode($line, true)['path'] ?? null;
			if ($path !== null && isset($run['slow_ran'][$path])) $keep .= $line;
		}
		foreach (array($lines => $keep, $f => json_encode(array('slow_only' => true) + $run)) as $to => $text) {
			$tmp = $to . '.' . getmypid() . '.tmp';
			if (@file_put_contents($tmp, $text) !== strlen($text) || !@touch($tmp, $then) || !@rename($tmp, $to)) { @unlink($tmp); break; }
		}
	}
}

/** The function sets named by the slow suites of the records kept: coverage_fnsets_prune() leaves them. */
function gate_slow_sets($dir): array {
	$sets = array();
	foreach (glob($dir . '/runs/*.json') ?: array() as $f) {
		foreach (json_decode((string)@file_get_contents($f), true)['slow_ran'] ?? array() as $set) if ($set !== '') $sets[$set] = true;
	}
	return $sets;
}

// ---------------------------------------------------------------------------
// Reuse
// ---------------------------------------------------------------------------

/**
 * Is a result a complete statement of what it depends on? True for a PHP
 * suite whose process reported its files and for a shell gate that declares
 * covers: (its covers is its whole declaration by rule, so one with none is
 * not). False for a crash or timeout (no files
 * reported), for a suite driving the site's web server (what that ran is not in
 * its include list; what a private copy's own server ran is), and for the live, prod-verify and deploy suites, which
 * are never reused.
 */
function gate_reach_complete(array $r, array $meta) {
	if (!in_array($r['status'] ?? '', array('pass', 'fail'), true)) return false;
	if (isset($r['note']) && strpos($r['note'], 'timed out') === 0) return false;
	if (isset($r['note']) && strpos($r['note'], 'lane worker exited') === 0) return false;
	if (in_array($meta['tier'] ?? '', array('live', 'deploy'), true)) return false;
	if (($meta['env'] ?? '') === 'prod-verify') return false;
	// What the site's web server ran is not known; what a private copy's own ran is (private_web.php).
	if (empty($r['web_traced']) && (in_array('dev-web', $meta['needs'] ?? array(), true) || !empty($r['web']))) return false;
	if (!empty($r['in_place'])) return false; // it tested the shared tree, not the copy its record names
	$is_sh = strtolower(pathinfo($r['path'] ?? '', PATHINFO_EXTENSION)) === 'sh';
	// A shell gate's covers is its whole declaration, so one that declares none
	// has said nothing about what it tests: it is never borrowed, it runs.
	if ($is_sh) return !empty($meta['covers']) && (!isset($r['note']) || strpos($r['note'], 'shell gate') === 0);
	return !empty($r['files']);
}

/**
 * Pure: may a recorded result stand in for running this suite on a tree
 * that differs from the record's by $changed? $meta is the suite's header
 * as discovered now; $rel is its path under public_html. Returns '' when
 * reusable, else the reason it is not.
 */
function gate_reuse_refusal(array $result, array $meta, $rel, array $changed, $debug_env_matches, array $code_unchanged = array(), array $fn_changes = array(), ?array $fixture_readers = null) {
	// Judged by today's rule as well as the one it was recorded under.
	if (empty($result['reach_complete']) || !gate_reach_complete($result + array('path' => $rel), $meta)) return 'reach not complete';
	if (($result['status'] ?? '') === 'fail') return 'a fail is never borrowed; it is re-proven here';
	if (($result['status'] ?? '') !== 'pass') return 'not a pass';
	if (!$debug_env_matches) return 'different debug environment';
	$key = 'public_html/' . ltrim($rel, '/');
	$entry = array('files' => array_values($result['files'] ?? array()), 'covers' => array_values($result['covers'] ?? array()));
	if (isset($result['functions']) && is_array($result['functions'])) $entry['functions'] = $result['functions'];
	if (isset($result['header'])) $entry['header'] = $result['header'];
	if (!empty($result['web_traced'])) $entry['web'] = $entry['web_traced'] = true;
	$sel = coverage_select(array(array('path' => $key, 'meta' => $meta)), array($key => $entry), $changed, $code_unchanged, $fn_changes, $fixture_readers);
	if ($sel['run_all'] !== '') return $sel['run_all'];
	if (isset($sel['selected'][$key])) return $sel['selected'][$key];
	return '';
}

/**
 * Decide reuse for a selection. $to_run: discovered records [{path, meta}];
 * $records: gate_records_load(), newest first; $my_tree: gate_tree_id(). Returns
 * [rel path => result with reused_from]. Every record is diffed at most once,
 * and only while a selected suite is still undecided. A run in a private copy
 * lends only to another: a copy lacks what git ignores and nobody linked (a
 * built app, for one), and a suite that found nothing to check there has not
 * checked it in the real tree. $agent is gate_agent_id(): a suite that reads the
 * agent's source borrows only from a run on the same one. $software is
 * gate_software_id(), and a run under another lends nothing; null asks for none. $why collects, for each
 * suite NOT borrowed, the refusal from the newest record that had it, so the
 * summary can say what blocked reuse (usually one widely loaded file).
 */
function gate_reuse_plan(array $to_run, iterable $records, $my_tree, $site_root, $root, $debug_on, &$why = null, $agent = null, $software = null) {
	$reused = array();
	if (!is_array($why)) $why = array();
	if ($my_tree === null) return $reused;
	$pending = array();
	foreach ($to_run as $d) $pending[harness_rel($d['path'], $root)] = $d['meta'];
	$failed = array(); // suite => what changed since each newer run it failed in
	$in_copy = private_copy_shared_root($root) !== null;
	foreach ($records as $run) {
		if (!$pending) break;
		$wanted = array_intersect_key($run['results'], $pending);
		// Not lent here, but a fail there still ends an older pass.
		$fails_only = !empty($run['private_copy']) && !$in_copy;
		if ($fails_only) $wanted = array_filter($wanted, function ($r) { return ($r['status'] ?? '') === 'fail'; });
		if (!$wanted) continue;
		if ($software !== null && ($run['software'] ?? null) !== $software) {
			foreach ($wanted as $rel => $r) $why[$rel] = $why[$rel] ?? 'PHP, PostgreSQL or Apache was another version';
			continue;
		}
		$changed = gate_changed_between($site_root, $run['tree'], $my_tree, $code_unchanged, $fn_changes);
		$local = array_filter($fn_changes, 'is_array');
		if ($changed === null) continue;
		$debug_matches = (bool)($run['debug_env'] ?? false) === (bool)$debug_on;
		$same_agent = $agent !== null && ($run['agent'] ?? null) === $agent;
		foreach ($wanted as $rel => $r) {
			// The function set is read only when a loaded file changed inside
			// function bodies: only then can it spare the suite.
			if (!empty($r['functions_set']) && $local && array_intersect_key($local, array_flip($r['files'] ?? array()))) {
				$set = coverage_fnset_get($root, $r['functions_set']);
				if ($set !== null) $r['functions'] = $set;
			}
			$refusal = gate_reuse_refusal($r, $pending[$rel], $rel, $changed, $debug_matches, $code_unchanged, $fn_changes, coverage_fixture_readers($root));
			// Failed since, on code that is the same to it: the older pass says nothing.
			foreach ($refusal === '' ? $failed[$rel] ?? array() : array() as $since) {
				if (gate_reuse_refusal($r, $pending[$rel], $rel, $since[0], true, $since[1], $since[2], coverage_fixture_readers($root)) !== '') continue;
				$why[$rel] = 'failed on this same code in a later run';
				unset($pending[$rel]);
				continue 2;
			}
			unset($r['functions']);
			if (($r['status'] ?? '') === 'fail') $failed[$rel][] = array($changed, $code_unchanged, $fn_changes);
			if ($fails_only) continue;
			if ($refusal === '' && !$same_agent && coverage_reads_agent('public_html/' . $rel, $r, $root)) $refusal = "the agent's source is another";
			if ($refusal !== '') { if (!isset($why[$rel])) $why[$rel] = $refusal; continue; }
			unset($why[$rel]);
			$r['reused_from'] = array(
				'run_id' => $run['run_id'], 'started' => $run['started'] ?? '',
				'holder' => gate_holder_describe($run),
			);
			$reused[$rel] = $r;
			unset($pending[$rel]);
		}
	}
	return $reused;
}
