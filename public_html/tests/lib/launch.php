<?php
/**
 * Starting one suite in its own process, and reading its result.
 *
 * This is all a suite can feel of the runner: its command line, its
 * environment, its open files, its time limit, and how its output becomes a
 * pass or a fail. So a change here reruns every suite under --changed
 * (coverage_select()), and a change to the rest of the runner does not.
 *
 * Loaded by tests/run.php, which loads the harness, the coverage map and the
 * gate first and sets $tier_arg.
 *
 * @version 1.3 - only a suite in core's tests/ stays root under a root runner
 * @version 1.2 - a suite's database session does not wait for the disk at each commit
 * @version 1.1 - what a suite's pages ran joins its result (private_web.php)
 * @version 1.0
 */

/**
 * A compile cache shared by every suite in the run. Each suite is a fresh PHP
 * process, and with opcache off on the CLI each one compiled the platform from
 * source — about an eighth of a small suite's time. The cache lives on disk
 * beside the coverage map, is checked against every file's mtime on every
 * include (revalidate_freq=0), and never holds anything under the temp
 * directories or the site's cache/ (the generated class map), where PHP is
 * written and rewritten within the same second. Returns '' when the cache cannot be set up, so a suite simply
 * runs uncached.
 */
function opcache_flags($root) {
	static $by_root = array(); // a private copy's run starts some suites from the real tree
	if (isset($by_root[$root])) return $by_root[$root];
	$by_root[$root] = '';
	$flags = &$by_root[$root];
	// The deploy tier runs as root on customer nodes during an upgrade; it
	// leaves nothing behind in their site cache, and gains nothing worth it.
	if (($GLOBALS['tier_arg'] ?? '') === 'deploy') return $flags;
	if (!extension_loaded('Zend OPcache')) return $flags;
	$dir = dirname($root) . '/cache/tests/opcache';
	if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return $flags;
	$blacklist = $dir . '/.blacklist';
	$lines = array_unique(array(rtrim(sys_get_temp_dir(), '/') . '/*', '/tmp/*', '/dev/shm/*',
		dirname($root) . '/cache/*'));
	if (@file_put_contents($blacklist, implode("\n", $lines) . "\n") === false) return $flags;
	$flags = '-d opcache.enable_cli=1 -d opcache.file_cache=' . escapeshellarg($dir)
		. ' -d opcache.file_cache_only=1 -d opcache.validate_timestamps=1 -d opcache.revalidate_freq=0'
		. ' -d opcache.blacklist_filename=' . escapeshellarg($blacklist) . ' ';
	return $flags;
}

/**
 * The function trace, prepended so it starts before the suite's first line
 * (tests/lib/function_trace.php). Only where xhprof is loaded; elsewhere a
 * suite reports files only and selects as files. The deploy tier is never
 * reused, so it is never traced.
 */
function function_trace_flags($root) {
	if (($GLOBALS['tier_arg'] ?? '') === 'deploy' || !extension_loaded('xhprof')) return '';
	return '-d auto_prepend_file=' . escapeshellarg($root . '/tests/lib/function_trace.php') . ' ';
}

/** Run a single test in a subprocess and normalize it to a result record. A
 *  hung test is killed after $timeout_s (coreutils `timeout`, exit 124/137). */
function run_one($d, $root, $timeout_s) {
	return run_one_finish(run_one_start($d, $root, $timeout_s));
}

/** Whether this runner is root. Only the deploy tier ever is. */
function runner_is_root() {
	return (function_exists('posix_geteuid') ? posix_geteuid() : (int)trim((string)shell_exec('id -u'))) === 0;
}

/**
 * The command that starts one suite, given the suite's own command line.
 *
 * A root runner (the deploy tier inside an upgrade or a publish) starts a
 * suite as the web user, with none of root's environment: a suite loads the
 * site, every active plugin's start-up file with it, and root runs no plugin
 * code. The one exception is a suite of core's own, in tests/, that declares
 * `needs: [root]`; a plugin's never stays root. Where the switch cannot be made
 * the suite is not run as root: its command becomes one that says why and
 * fails.
 */
function runner_suite_command($d, $root, $command) {
	$core = strpos($d['path'], rtrim($root, '/') . '/tests/') === 0;
	if (!runner_is_root() || ($core && in_array('root', $d['meta']['needs'] ?? array(), true))) {
		return 'exec ' . $command;
	}
	$as = DeploymentHelper::asWebUser($command, $root);
	if ($as['refused'] !== '') {
		return 'echo ' . escapeshellarg('Not run: ' . $as['refused']) . ' >&2; exit 1';
	}
	return $as['command'];
}

/** Start one suite's subprocess and return the handle run_one_finish() reads. */
function run_one_start($d, $root, $timeout_s) {
	// In a private copy, a suite about the installed site runs from the real
	// tree (tests/lib/private_copy.php).
	if (!empty($d['_in_place'])) {
		$d['path'] = $d['_in_place'] . '/' . harness_rel($d['path'], $root);
		$root = $d['_in_place'];
	}
	$path = $d['path'];
	$is_sh = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'sh';
	// A suite runs as plain CLI PHP: the unlock windows live in RamStore, which
	// a CLI process uses as the web does, so nothing needs APCu turned on. The
	// suites that test APCu itself (the class map) start their own processes
	// with the flag they need.
	$inner = $is_sh
		? 'bash ' . escapeshellarg($path)
		: escapeshellarg(PHP_BINARY) . ' ' . opcache_flags($root) . function_trace_flags($root) . escapeshellarg($path) . ' --json';
	// -k 5s sends SIGKILL 5s after SIGTERM if the test ignores the term.
	//
	// The child starts with ONLY stdio open. This process inherits descriptors
	// from whatever invoked it and holds bookkeeping handles of its own (the
	// test-db lane's files), and PHP's proc_open passes every one of them to
	// the child - so without this, a test behaves differently in the gate than
	// run alone (a red gate over a green test, observed 2026-08-30 when leaked
	// fds >= 10 killed installer_contract's keepalive launcher). bash, not sh:
	// dash cannot express closing a two-digit descriptor.
	$closes = '';
	for ($fd = 3; $fd <= 31; $fd++) { $closes .= ' ' . $fd . '>&-'; }
	// What a suite's database sessions start with, and those of the processes it
	// starts (libpq reads PGOPTIONS).
	$pg = array();
	// A commit does not wait for the disk to confirm it, which is a third of
	// some suites' time. Every session sees the commit at once all the same; only a
	// crash of the whole machine could lose the last of them. Not where a suite
	// runs on somebody's site.
	if (($GLOBALS['tier_arg'] ?? '') !== 'deploy' && ($d['meta']['env'] ?? '') !== 'prod-verify') $pg[] = '-c synchronous_commit=off';
	// A `parallel: true` shell gate runs beside suites that use the database.
	// It works with stand-ins, and any real session one opens is read-only,
	// as harness_boot() makes a pooled PHP suite's.
	if ($is_sh && !empty($d['meta']['parallel'])) $pg[] = '-c default_transaction_read_only=on';
	$pg_options = $pg ? 'PGOPTIONS=' . escapeshellarg(implode(' ', $pg)) . ' ' : '';
	// The suite's name rides along, so a change the git guard refuses names it.
	$cmd = 'bash -c ' . escapeshellarg(
		'exec' . $closes . '; ' . runner_suite_command($d, $root,
			'env ' . (!empty($d['_in_place']) ? '-u ' . PRIVATE_COPY_ENV . ' -u ' . WORKER_DATABASE_ENV . ' -u ' . PRIVATE_WEB_ENV . ' ' : '')
			. PRIVATE_WEB_SUITE_ENV . '=' . escapeshellarg(private_web_note_name(harness_rel($path, $root))) . ' '
			. (!empty($d['_database']) ? WORKER_DATABASE_ENV . '=' . escapeshellarg($d['_database']) . ' ' : '') . $pg_options . REPO_GUARD_SUITE_ENV . '=' . escapeshellarg(preg_replace('/[^A-Za-z0-9_.:-]/', '_', (string)$d['meta']['name']))
			. ' timeout -k 5s ' . (int)$timeout_s . 's ' . $inner));

	// Capture stdout/stderr to temp files, not pipes: a child that writes more
	// than the ~64KB pipe buffer to one stream before we drain it would deadlock.
	// With files the child never blocks, and proc_close() waits for exit.
	$out = tmpfile();
	$err = tmpfile();
	// stdin is /dev/null: a suite inherited the runner's (a terminal, or a
	// pipe that never closes), and anything in it that reads stdin, as an
	// engine stub does, waited out its own timeout on every call.
	$descriptors = array(0 => array('file', '/dev/null', 'r'), 1 => $out, 2 => $err);
	$start = microtime(true);
	$proc = proc_open($cmd, $descriptors, $pipes, $root);
	return array('d' => $d, 'root' => $root, 'timeout_s' => $timeout_s, 'is_sh' => $is_sh,
		'proc' => $proc, 'out' => $out, 'err' => $err, 'start' => $start);
}

/**
 * Wait for a started suite and normalize it to a result record. $exit is the
 * code proc_get_status() already reported when a pool saw the process end:
 * PHP hands an exit code out once, so proc_close() would then answer -1.
 */
function run_one_finish(array $h, $exit = null) {
	$r = run_one_finish_raw($h, $exit);
	// Is this result a complete statement of what it depends on? Decided here,
	// where the suite's header is at hand, so a lane worker's results carry it too.
	if (!empty($h['d']['_in_place'])) $r['in_place'] = true;
	if (!empty($h['d']['_database'])) $r['worker_database'] = true;
	$r['header'] = coverage_header_id($h['d']['meta']);
	$r['reach_complete'] = gate_reach_complete($r, $h['d']['meta']);
	return $r;
}

function run_one_finish_raw(array $h, $exit = null) {
	$d = $h['d']; $root = $h['root']; $timeout_s = $h['timeout_s']; $is_sh = $h['is_sh'];
	$path = $d['path']; $out = $h['out']; $err = $h['err'];
	$closed = proc_close($h['proc']);
	if ($exit === null) $exit = $closed;
	$ms = (int)round((microtime(true) - $h['start']) * 1000);
	rewind($out); $stdout = stream_get_contents($out); fclose($out);
	rewind($err); $stderr = stream_get_contents($err); fclose($err);

	// timeout(1) exits 124 (killed after grace) or 137 (SIGKILL) on expiry.
	if ($exit === 124 || $exit === 137) {
		return array(
			'name' => $d['meta']['name'], 'path' => harness_rel($path, $root),
			'tier' => $d['meta']['tier'], 'env' => $d['meta']['env'],
			'status' => 'fail',
			'stats' => array('total' => 0, 'passed' => 0, 'failed' => 1, 'skipped' => 0),
			'sections' => array(), 'duration_ms' => $ms, 'exit' => $exit,
			'note' => "timed out after {$timeout_s}s (killed)",
			'files' => array(), 'covers' => $d['meta']['covers'] ?? array(),
		);
	}

	$contract = extract_contract($stdout);

	if ($contract && isset($contract['stats'])) {
		$failed = ($contract['stats']['failed'] > 0) || ($exit !== 0 && $exit !== 1);
		// Asked of a private copy's own server, what the pages ran is known, and is reach like the suite's own.
		$web_traced = false;
		if (!empty($contract['web']) && empty($d['_in_place'])) {
			$pages = private_web_reach(harness_rel($path, $root), $h['start']);
			$web_traced = $pages['complete'] && !private_web_left($pages['files'], $pages['functions'])
				&& !private_web_left($contract['files'] ?? array(), $contract['functions'] ?? null);
			if ($web_traced) {
				$contract['files'] = array_values(array_unique(array_merge($contract['files'] ?? array(), $pages['files'])));
				if ($pages['functions'] === null) unset($contract['functions']);
				elseif (!empty($contract['functions'])) $contract['functions'] = array_values(array_unique(array_merge($contract['functions'], $pages['functions'])));
			}
		}
		// Every page of the site it saw came some other way, and that way leads to the real site.
		$elsewhere = !$failed && empty($contract['web']) && empty($d['_in_place']) && empty($contract['stats']['skipped'])
			&& in_array('dev-web', $d['meta']['needs'] ?? array(), true) && private_web_about() !== null;
		if ($elsewhere) {
			$failed = true;
			$contract['stats']['failed']++;
		}
		return ($elsewhere ? array('note' => 'it says needs: [dev-web] and asked this copy\'s server for nothing. Ask through harness_request(), or say needs: [dev-web, installed-site] if its own client must ask the real site') : array()) + array(
			'name' => $contract['name'], 'path' => harness_rel($path, $root),
			'tier' => $d['meta']['tier'], 'env' => $d['meta']['env'],
			'status' => $failed ? 'fail' : 'pass',
			'stats' => $contract['stats'], 'sections' => $contract['sections'] ?? array(),
			'duration_ms' => $contract['duration_ms'] ?? $ms, 'exit' => $exit,
			'files' => $contract['files'] ?? array(), 'covers' => $d['meta']['covers'] ?? array(),
		) + (!empty($contract['web']) ? array('web' => true) : array()) + ($web_traced ? array('web_traced' => true) : array()) + (!empty($contract['functions']) && is_array($contract['functions'])
			// Stored once per distinct set; the result carries its id.
			&& ($set = coverage_fnset_put($root, $contract['functions'])) !== ''
			? array('functions_set' => $set) : array());
	}

	// A declared .php test MUST emit a result contract. If it doesn't, it either
	// crashed or was never converted to the harness — always a failure, no matter
	// what it exited with (an unconverted test that prints "Failed" but exits 0
	// must not read as green). Shell gates carry no contract by design and keep
	// exit-code semantics — that is their contract.
	if ($is_sh) {
		$status = ($exit === 0) ? 'pass' : 'fail';
		$note = 'shell gate (exit-code only)' . ($exit !== 0 ? '; exit=' . $exit : '');
	} else {
		$status = 'fail';
		$note = 'no result contract emitted' . ($exit !== 0 ? '; exit=' . $exit : '');
		// A suite the root runner would not start says why on its first line.
		if (preg_match('/^Not run: [^\n]*/', ltrim($stderr), $nr)) {
			$note = $nr[0];
		}
	}
	$tail = trim(substr($stderr !== '' ? $stderr : $stdout, -400));
	// cargo says which test failed, and why, on stdout, and on stderr only that one did.
	if ($is_sh && $status === 'fail' && trim($stderr) !== '') $tail = trim(substr($stdout, -2000)) . "\n" . $tail;
	// A shell gate names each failed check on a "FAIL:" line. Carried with the
	// result, so a failure says which check it was: a publish refused by a gate
	// once reported only "exit=1", and nothing recorded what had failed.
	$fail_lines = array();
	if ($is_sh && $status === 'fail') {
		foreach (preg_split('/\R/', $stdout) as $l) {
			if (preg_match('/^\s*FAIL:\s*(.+)$/', $l, $fm) || preg_match('/^---- (.+) stdout ----$/', $l, $fm)) $fail_lines[] = trim($fm[1]);
			if (count($fail_lines) === 5) break;
		}
	}
	return array(
		'name' => $d['meta']['name'], 'path' => harness_rel($path, $root),
		'tier' => $d['meta']['tier'], 'env' => $d['meta']['env'],
		'status' => $status, 'stats' => $is_sh ? shell_gate_stats($stdout, $status)
			: array('total' => 0, 'passed' => 0, 'failed' => $status === 'fail' ? 1 : 0, 'skipped' => 0),
		'sections' => array(), 'duration_ms' => $ms, 'exit' => $exit,
		'note' => $note, 'output_tail' => $tail, 'fail_lines' => $fail_lines,
		'files' => array(), 'covers' => $d['meta']['covers'] ?? array(),
	);
}

/**
 * A shell gate's check counts, read from the "PASS:", "FAIL:" and "SKIP:" lines
 * its checks print. The exit code alone still decides pass or fail; the counts
 * are for the summary, where a gate of twenty checks once showed as none, and a
 * gate whose checks had stopped running looked the same as one that passed. A
 * gate that fails without naming a check counts as one failed check.
 */
function shell_gate_stats($stdout, $status) {
	$n = array('PASS' => 0, 'FAIL' => 0, 'SKIP' => 0);
	if (preg_match_all('/^\s*(PASS|FAIL|SKIP):/m', (string)$stdout, $m)) {
		foreach ($m[1] as $word) $n[$word]++;
	}
	if ($status === 'fail' && $n['FAIL'] === 0) $n['FAIL'] = 1;
	// A passing gate may print another script's FAIL line while proving it refuses.
	if ($status === 'pass') $n['FAIL'] = 0;
	return array('total' => $n['PASS'] + $n['FAIL'] + $n['SKIP'],
		'passed' => $n['PASS'], 'failed' => $n['FAIL'], 'skipped' => $n['SKIP']);
}

/** Pull the JSON contract from a subprocess's stdout via the sentinel. */
function extract_contract($stdout) {
	$pos = strrpos($stdout, JOINERY_RESULT_SENTINEL);
	if ($pos === false) return null;
	$json = substr($stdout, $pos + strlen(JOINERY_RESULT_SENTINEL));
	$nl = strpos($json, "\n");
	if ($nl !== false) $json = substr($json, 0, $nl);
	$decoded = json_decode(trim($json), true);
	return is_array($decoded) ? $decoded : null;
}
