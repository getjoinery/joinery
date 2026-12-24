<?php
/**
 * Which suites of a run may be beside each other.
 *
 * The runner's order: the test-db lane starts in its own process. Beside it the
 * pool runs, first its PHP suites, then its shell gates; the serial batch
 * starts when the last PHP suite of the pool has ended, and the shell gates go
 * on beside it. The lane is joined; then come the suites of another tier that
 * use the lane's database; the `alone: true` suites run last, one at a time.
 *
 * In a private copy most database suites leave the serial batch: each runs on a
 * worker's own database (tests/lib/worker_databases.php), beside everything else
 * from the start.
 *
 * A pooled PHP suite reads the settings and the tree the serial batch writes
 * to, so those two never meet. A pooled shell gate works in a scratch folder
 * with stand-ins for the services it calls, and shares neither.
 *
 * @version 1.3 - harness_time_limit(): a suite that takes turns on the test database's plugins may wait for them
 * @version 1.2 - a suite of another tier that switches to the test database waits for the lane,
 *                which is on that database: two of them met in a plugin sync
 * @version 1.1 - pooled shell gates are a batch of their own, beside the serial batch;
 *                harness_next_gate(): one gate that builds with cargo at a time;
 *                run_batches() runs them
 * @version 1.0
 */

require_once(__DIR__ . '/test_plugins.php');

/**
 * Needs that only one running suite may hold. Every gate that builds with cargo
 * uses the one build folder of sync/, which cargo locks: a second one started
 * beside the first would sit in a slot, waiting, with its own timeout running.
 */
const HARNESS_ONE_AT_A_TIME_NEEDS = array('rust');

/** How many `parallel: true` suites run at once, beside the test-db lane and the serial batch. */
const PARALLEL_WIDTH = 3;

/** Does a suite with this source switch to the site's test database? */
function harness_switches_database(string $source): bool {
	return (bool)preg_match('/\b(?:harness_test_mode|set_test_mode)\s*\(/', $source);
}

/** Is this suite on the site's test database, by its tier or by what its file says? */
function harness_on_test_database(array $d): bool {
	return $d['meta']['tier'] === 'test-db'
		|| (is_file($d['path']) && harness_switches_database((string)file_get_contents($d['path'])));
}

/**
 * The seconds a suite may take before it is killed: what its header says, unless
 * --timeout= overrides every test's. One that waits its turn for the test database's
 * plugins gets the longest wait on top, since another session's suite may have them.
 */
function harness_time_limit(array $d, ?int $override): int {
	$own = $override ?? (int)($d['meta']['timeout'] ?? 180);
	return $own + (is_file($d['path']) && harness_holds_test_plugins((string)file_get_contents($d['path'])) ? TEST_PLUGINS_WAIT_S : 0);
}

/**
 * Split the selected suites into the runner's batches. Each keeps the order it
 * was given. The lane is empty when nothing would run beside it: its suites
 * are then in the serial batch, in their place, and so are the ones that would
 * have waited for it.
 *
 * @param array $records discovery records, each with its parsed header in 'meta'
 * @param bool $beside may suites run beside each other in this run (false for --serial and --only)
 * @return array{lane: array, pool: array, gates: array, serial: array, after_lane: array, alone: array, refused: array}
 *         after_lane holds the suites of another tier that use the lane's database;
 *         pool holds the pooled PHP suites and gates the pooled shell gates, in the order
 *         harness_order_gates() gives; refused holds [record, reason] pairs: a header that
 *         asks for what it may not have
 */
function harness_split_batches(array $records, bool $beside): array {
	$out = array('lane' => array(), 'pool' => array(), 'gates' => array(), 'serial' => array(), 'after_lane' => array(), 'alone' => array(), 'refused' => array());
	$rest = array();
	foreach ($records as $d) {
		$meta = $d['meta'];
		if (!empty($meta['alone']) && !empty($meta['parallel'])) {
			$out['refused'][] = array($d, "'alone: true' and 'parallel: true' contradict each other");
		} elseif (!empty($meta['parallel']) && $meta['tier'] !== 'safe') {
			$out['refused'][] = array($d, "'parallel: true' is for safe-tier suites only; this one is tier '" . $meta['tier'] . "'");
		} elseif (!empty($meta['alone'])) {
			$out['alone'][] = $d;
		} else {
			$rest[] = $d;
		}
	}

	$is_lane = function (array $d): bool { return $d['meta']['tier'] === 'test-db'; };
	$lane = array_filter($rest, $is_lane);
	$has_lane = $beside && $lane && count($lane) < count($rest);
	foreach ($rest as $d) {
		if ($has_lane && $is_lane($d)) {
			$out['lane'][] = $d;
		} elseif ($beside && !empty($d['meta']['parallel'])) {
			$out[harness_is_shell_gate($d) ? 'gates' : 'pool'][] = $d;
		} elseif ($has_lane && !harness_is_shell_gate($d) && harness_on_test_database($d)) {
			$out['after_lane'][] = $d;
		} else {
			$out['serial'][] = $d;
		}
	}
	$out['gates'] = harness_order_gates($out['gates']);
	return $out;
}

/** Is this discovery record a shell gate? */
function harness_is_shell_gate(array $d): bool {
	return strtolower(pathinfo($d['path'], PATHINFO_EXTENSION)) === 'sh';
}

/** The needs of a record that only one running suite may hold. */
function harness_exclusive_needs(array $d): array {
	return array_values(array_intersect($d['meta']['needs'] ?? array(), HARNESS_ONE_AT_A_TIME_NEEDS));
}

/**
 * The order the pooled gates start in: those that must follow one another
 * first, then the longest declared timeout first, so no long gate is left
 * running on its own at the end. Gates that compare equal keep their order.
 */
function harness_order_gates(array $gates): array {
	usort($gates, function (array $a, array $b): int {
		$x = array(harness_exclusive_needs($a) ? 1 : 0, (int)($a['meta']['timeout'] ?? 0));
		$y = array(harness_exclusive_needs($b) ? 1 : 0, (int)($b['meta']['timeout'] ?? 0));
		return $y <=> $x;
	});
	return $gates;
}

/**
 * The key in $queue of the first gate that may start beside $running, or null
 * when each one left needs something a running suite holds.
 *
 * @param array $queue discovery records, in starting order
 * @param array $running the records of the suites running in the pool
 */
function harness_next_gate(array $queue, array $running) {
	$held = array();
	foreach ($running as $d) {
		foreach (harness_exclusive_needs($d) as $need) $held[$need] = true;
	}
	foreach ($queue as $k => $d) {
		if (!array_intersect_key(array_flip(harness_exclusive_needs($d)), $held)) return $k;
	}
	return null;
}

/**
 * Run the pool and the serial batch, handing each result to $done as it lands.
 * Four things share this loop (the top of this file says why):
 *
 * - the pooled PHP suites, PARALLEL_WIDTH at a time. The harness makes their
 *   database session read-only, so a pooled suite that writes fails on its own
 *   write rather than against a neighbour;
 * - the serial batch, one at a time, once the last pooled PHP suite has ended;
 * - the pooled shell gates, in whatever pool slots are free, beside the serial
 *   batch. run_one_start() makes their database sessions read-only too;
 *
 * - $workers, suites that each run on a database of their own, one per name in
 *   $databases. They share no rows with anything, so they wait for nothing.
 *
 * $tick runs while the loop waits, so the test-db lane's completions still
 * print as they land.
 */
function run_batches(array $pool, array $gates, array $serial, $root, $timeout_override, callable $done, callable $tick, array $workers = array(), array $databases = array()) {
	$start = function (array $d) use ($root, $timeout_override) {
		return run_one_start($d, $root, harness_time_limit($d, $timeout_override));
	};
	$running = array(); // the pool's slots: handles from run_one_start()
	$current = null;    // the serial batch's one
	$working = array(); // database name => the handle of the suite running on it
	if (!$databases) { $serial = array_merge($workers, $serial); $workers = array(); }
	while ($pool || $gates || $serial || $workers || $running || $working || $current !== null) {
		foreach ($databases as $name) {
			if ($workers && !isset($working[$name])) $working[$name] = $start(array_shift($workers) + array('_database' => $name));
		}
		while (count($running) < PARALLEL_WIDTH) {
			if ($pool) {
				$running[] = $start(array_shift($pool));
				continue;
			}
			$k = harness_next_gate($gates, array_column($running, 'd'));
			if ($k === null) break;
			$running[] = $start($gates[$k]);
			unset($gates[$k]);
		}
		if ($current === null && $serial && !$pool
				&& !array_filter($running, function ($h) { return !$h['is_sh']; })) {
			$current = $start(array_shift($serial));
		}
		foreach ($running as $i => $h) {
			$st = proc_get_status($h['proc']);
			if ($st['running']) continue;
			unset($running[$i]);
			$done(run_one_finish($h, $st['exitcode']));
		}
		foreach ($working as $name => $h) {
			$st = proc_get_status($h['proc']);
			if ($st['running']) continue;
			unset($working[$name]);
			$done(run_one_finish($h, $st['exitcode']));
		}
		if ($current !== null) {
			$st = proc_get_status($current['proc']);
			if (!$st['running']) {
				$h = $current;
				$current = null;
				$done(run_one_finish($h, $st['exitcode']));
			}
		}
		$tick();
		if ($running || $working || $current !== null) usleep(20000);
	}
}
