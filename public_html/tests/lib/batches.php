<?php
/**
 * Which suites of a run may be beside each other.
 *
 * The runner's order: the test-db lane starts in its own process; the pool of
 * `parallel: true` suites runs beside it, then the serial batch does; the lane
 * is joined; the `alone: true` suites run last, one at a time.
 *
 * @version 1.0
 */

/**
 * Split the selected suites into the runner's batches. Each keeps the order it
 * was given. The lane is empty when nothing would run beside it: its suites
 * are then in the serial batch, in their place.
 *
 * @param array $records discovery records, each with its parsed header in 'meta'
 * @param bool $beside may suites run beside each other in this run (false for --serial and --only)
 * @return array{lane: array, pool: array, serial: array, alone: array, refused: array} refused
 *         holds [record, reason] pairs: a header that asks for what it may not have
 */
function harness_split_batches(array $records, bool $beside): array {
	$out = array('lane' => array(), 'pool' => array(), 'serial' => array(), 'alone' => array(), 'refused' => array());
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
			$out['pool'][] = $d;
		} else {
			$out['serial'][] = $d;
		}
	}
	return $out;
}
