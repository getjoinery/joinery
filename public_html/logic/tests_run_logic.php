<?php
/**
 * API action: tests_run — execute a test tier batch or a single declared test
 * and return its result contract as JSON. Powers the superadmin test dashboard
 * at /tests/.
 *
 * POST /api/v1/action/tests_run (browser session, permission 10). Params:
 *   tier  — safe | db | test-db | live   (batch run; default safe)
 *   test  — a discovered test's repo-relative path (single-test run; optional)
 *   filter — substring to narrow a tier batch (optional)
 * A `test` path is validated against discovery before it is ever passed to a
 * subprocess, so the action can only ever run a file the runner already knows —
 * it is not a general shell.
 *
 * Everything is executed through tests/run.php --json in a subprocess (the same
 * tier enforcement, env gate, and subprocess isolation the CLI gets). The run
 * goes on in the background: this action answers with a run_id at once, and
 * tests_run_result returns the runner's aggregate contract, verbatim under
 * `run`, once it has finished.
 *
 * @version 1.2.1 - only the signed-in page starts a run, never an API key
 * @version 1.2.0 - the run is detached and its result read by tests_run_result,
 *   so no request outlives the proxy's 100 s while a suite runs.
 * @changelog 1.1.0 - Spawn via the CLI binary (harness_php_cli) so it works
 *   under php-fpm; capture child output to temp files to avoid pipe deadlock.
 */

require_once(__DIR__ . '/../includes/PathHelper.php');

function tests_run_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('tests/lib/discovery.php'));

	$session = SessionControl::get_instance();
	if (!Access::decide(10, $session)) {
		return LogicResult::error('Superadmin permission required.');
	}
	// The runner starts browsers and other programs and writes outside PHP's
	// own folders, none of which a fenced PHP service may do.
	if (PhpSandbox::fenced()) {
		return LogicResult::error('Tests cannot be started from the browser on this server: its PHP service is fenced. '
			. 'Run them in a terminal: php tests/run.php safe');
	}

	$root = PathHelper::getIncludePath(''); // public_html root, trailing slash
	$root = rtrim($root, '/');

	$valid_tiers = array('safe', 'db', 'test-db', 'live');
	$tier = isset($input['tier']) && in_array($input['tier'], $valid_tiers, true) ? $input['tier'] : 'safe';
	$filter = isset($input['filter']) ? (string)$input['filter'] : '';
	$test = isset($input['test']) ? (string)$input['test'] : '';
	// Real-external-effect runs (the live tier, or a prod-verify test) require an
	// explicit confirm flag SERVER-SIDE — the dashboard confirm is client-side JS,
	// so a bare POST could otherwise fire a live send / Stripe charge / remote
	// action with no acknowledgement of the side effect.
	$confirmed = !empty($input['confirm']);

	// Use the CLI binary, not PHP_BINARY — under php-fpm the latter is the fpm
	// binary and would print usage instead of running the runner.
	$cmd = escapeshellarg(harness_php_cli()) . ' ' . escapeshellarg($root . '/tests/run.php');

	if ($test !== '') {
		// Validate the single test against discovery — never trust the path.
		$discovered = harness_discover($root);
		$match = null;
		foreach ($discovered['declared'] as $d) {
			if (harness_rel($d['path'], $root) === $test) { $match = $d; break; }
		}
		if ($match === null) {
			return LogicResult::error('Unknown test: ' . $test);
		}
		if (($match['meta']['tier'] === 'live' || $match['meta']['env'] === 'prod-verify') && !$confirmed) {
			return LogicResult::error('This test has real external effects ('
				. $match['meta']['tier'] . '/' . $match['meta']['env']
				. '). Re-run with confirm=true to acknowledge the side effect.');
		}
		$cmd .= ' ' . escapeshellarg($match['meta']['tier'])
			. ' --only=' . escapeshellarg($test) . ' --json';
	} else {
		if ($tier === 'live' && !$confirmed) {
			return LogicResult::error('The live tier runs tests with real external effects '
				. '(mail, Stripe, storage, remote hosts). Re-run with confirm=true to acknowledge.');
		}
		$cmd .= ' ' . escapeshellarg($tier) . ' --json';
		if ($filter !== '') $cmd .= ' --filter=' . escapeshellarg($filter);
	}

	// The run goes on in the background and this request answers at once: a
	// suite can run far longer than a proxy holds a request open (Cloudflare
	// gives up at 100 s), so the page asks tests_run_result for the outcome.
	$dir = tests_run_dir($root);
	if ($dir === null) {
		return LogicResult::error('Could not make the folder test runs write their results to.');
	}
	tests_run_prune($dir);
	$run_id = bin2hex(random_bytes(8));
	$part = $dir . '/' . $run_id . '.part';
	// The shell's own id first: a run killed before it writes .exit (out of
	// memory, a restart) is found by tests_run_result as no longer running.
	$inner = 'echo $$ > ' . escapeshellarg($dir . '/' . $run_id . '.pid') . '; '
		. $cmd . ' > ' . escapeshellarg($part) . ' 2> ' . escapeshellarg($dir . '/' . $run_id . '.err')
		. '; echo $? > ' . escapeshellarg($dir . '/' . $run_id . '.exit')
		. '; mv ' . escapeshellarg($part) . ' ' . escapeshellarg($dir . '/' . $run_id . '.json');
	// Made before the run starts, so a result asked for at once finds the run.
	if (@file_put_contents($part, '') === false) {
		return LogicResult::error('Could not start the test runner.');
	}
	// setsid: its own session, so the request ending does not end it.
	$launch = 'setsid nohup bash -c ' . escapeshellarg($inner) . ' > /dev/null 2>&1 &';
	$proc = proc_open(array('bash', '-c', $launch), array(0 => array('file', '/dev/null', 'r'),
		1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes, $root);
	if (!is_resource($proc)) {
		@unlink($part);
		return LogicResult::error('Could not start the test runner.');
	}
	proc_close($proc);

	return LogicResult::render(array('run_id' => $run_id));
}

/**
 * The folder dashboard runs write their output to (cache/tests_runs beside
 * public_html), made on first use; null when it cannot be made.
 */
function tests_run_dir(string $root): ?string {
	$dir = dirname($root) . '/cache/tests_runs';
	if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
		return null;
	}
	// mkdir's mode passes through the umask; the group (the tree's people,
	// and the tests that check these runs) writes here too.
	@chmod($dir, 0770);
	return $dir;
}

/** Runs older than a day are gone: their page was closed long ago. */
function tests_run_prune(string $dir): void {
	foreach (glob($dir . '/*.{json,err,exit,part,pid}', GLOB_BRACE) ?: array() as $f) {
		if (@filemtime($f) < time() - 86400) {
			@unlink($f);
		}
	}
}

function tests_run_logic_descriptor() {
	return array(
		'requires_session' => true,
		// Superadmin only, from the dashboard's signed-in page: no API key starts a run.
		'auth' => array('requires_browser_session' => true, 'min_user_permission' => 10),
		'description' => 'Start a test tier batch or a single declared test; tests_run_result returns its result contract',
		'input' => [
			'tier' => ['type' => 'string', 'required' => false, 'label' => 'Tier: safe, db, test-db or live (safe by default)'],
			'filter' => ['type' => 'string', 'required' => false, 'label' => 'Name filter'],
			'test' => ['type' => 'string', 'required' => false, 'label' => 'Single test file'],
			'confirm' => ['type' => 'bool', 'required' => false, 'label' => 'Acknowledge real external effects (live tier / prod-verify)'],
		],
	);
}
