<?php
/** @joinery-test
 * name: markets_reach
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [plugins/joinery_markets/includes/Markets.php, plugins/joinery_markets/includes/MarketSessions.php]
 */
/**
 * PURPOSE: The window the chart asks a source for (Markets::reachFor()) holds
 * the bars it was asked to hold.
 *
 * The exchange's own calendar is laid out here for 1995 to 2034: weekends, the
 * yearly holidays, the days it closed for mourning, an attack and a storm, and
 * the half days. From it, the bars of a symbol that trades in every one are
 * counted for windows ending on every day of 2007 to 2034, early in the day
 * (when that day has no bar yet) and late.
 *
 * Run:  php plugins/joinery_markets/tests/markets_reach_test.php
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

/** The nth (from 1; -1 is the last) given weekday (0 is Sunday) of a month. */
function mrt_nth(int $year, int $month, int $weekday, int $n): string {
	if ($n < 0) {
		$last = gmmktime(0, 0, 0, $month + 1, 0, $year);
		return gmdate('Y-m-d', $last - (((int)gmdate('w', $last) - $weekday + 7) % 7) * 86400);
	}
	$first = gmmktime(0, 0, 0, $month, 1, $year);
	return gmdate('Y-m-d', $first + ((($weekday - (int)gmdate('w', $first) + 7) % 7) + 7 * ($n - 1)) * 86400);
}

/** A fixed-date holiday as kept: Friday for a Saturday, Monday for a Sunday. */
function mrt_kept(string $date): string {
	$t = strtotime($date . ' UTC');
	$shift = array('6' => -86400, '0' => 86400);
	return gmdate('Y-m-d', $t + ($shift[gmdate('w', $t)] ?? 0));
}

/** Good Friday, by the anonymous Gregorian reckoning of Easter. */
function mrt_good_friday(int $y): string {
	$a = $y % 19; $b = intdiv($y, 100); $c = $y % 100;
	$h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
	$l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
	$m = intdiv($a + 11 * $h + 22 * $l, 451);
	$n = $h + $l - 7 * $m + 114;
	return gmdate('Y-m-d', gmmktime(0, 0, 0, intdiv($n, 31), $n % 31 + 1, $y) - 2 * 86400);
}

$closed = array_fill_keys(array('2001-09-11', '2001-09-12', '2001-09-13', '2001-09-14', '2004-06-11', '2007-01-02',
	'2012-10-29', '2012-10-30', '2018-12-05', '2025-01-09'), true);
$short = array();
for ($y = 1995; $y <= 2034; $y++) {
	foreach (array(mrt_nth($y, 1, 1, 3), mrt_nth($y, 2, 1, 3), mrt_good_friday($y), mrt_nth($y, 5, 1, -1), mrt_kept("$y-07-04"),
			mrt_nth($y, 9, 1, 1), mrt_nth($y, 11, 4, 4), mrt_kept("$y-12-25")) as $day) {
		$closed[$day] = true;
	}
	if (gmdate('w', gmmktime(0, 0, 0, 1, 1, $y)) !== '6') $closed[mrt_kept("$y-01-01")] = true;
	if ($y >= 2022) $closed[mrt_kept("$y-06-19")] = true;
	$short[gmdate('Y-m-d', strtotime(mrt_nth($y, 11, 4, 4) . ' UTC') + 86400)] = true;
	$short["$y-12-24"] = $short["$y-07-03"] = true;
}

// Every trading day: exchange midnight, and whether it is a half day.
$days = array();
for ($d = MarketSessions::dayStart(gmmktime(12, 0, 0, 1, 2, 1995)); $d < gmmktime(0, 0, 0, 12, 31, 2034); $d = MarketSessions::nextTradingDay($d)) {
	$date = gmdate('Y-m-d', $d + 43200);
	if (!isset($closed[$date])) $days[] = array($d, isset($short[$date]));
}

section('The calendar this counts with');
$per_year = array_count_values(array_map(function (array $d): string { return gmdate('Y', $d[0] + 43200); }, $days));
check($per_year['2001'] === 248 && $per_year['2012'] === 250 && $per_year['2024'] === 252 && $per_year['2025'] === 250,
	'trading days in 2001, 2012, 2024 and 2025 are the exchange\'s own 248, 250, 252 and 250', json_encode($per_year));

/** How many bars one day has at or before a moment in it, or at or after one. */
$bars_in_day = function (array $day, int $step, bool $extended, int $from, int $to): int {
	$open = $day[0] + ($extended ? MarketSessions::PRE_OPEN : MarketSessions::OPEN);
	$close = $day[0] + ($day[1] ? ($extended ? 61200 : 46800) : ($extended ? MarketSessions::POST_CLOSE : MarketSessions::CLOSE));
	$first = max(0, (int)ceil(($from - $open) / $step));
	$last = min(intdiv($close - $open, $step) - 1, (int)floor(($to - $open) / $step));
	return max(0, $last - $first + 1);
};

section('A window holds the bars it is asked for');
foreach (array('D' => array(1, 20, 420, 1500, 3000), '30m' => array(1, 200, 3000, 5000), '15m' => array(200, 3000), '5m' => array(200, 3000, 5000), '1m' => array(1500, 5000)) as $interval => $counts) {
	foreach ($interval === 'D' ? array(false) : array(false, true) as $extended) {
		$step = $interval === 'D' ? 86400 : MarketSessions::INTERVAL_SECONDS[$interval];
		// Bars of every day so far, so a window is two lookups and its two end days.
		$before = array(0);
		foreach ($days as $i => $day) {
			$before[] = $before[$i] + ($interval === 'D' ? 1 : $bars_in_day($day, $step, $extended, 0, PHP_INT_MAX));
		}
		$starts = array_column($days, 0);
		$at = function (int $t) use ($starts): int {   // the last trading day starting at or before $t
			$lo = 0; $hi = count($starts) - 1;
			while ($lo < $hi) { $mid = intdiv($lo + $hi + 1, 2); if ($starts[$mid] <= $t) $lo = $mid; else $hi = $mid - 1; }
			return $lo;
		};
		foreach ($counts as $count) {
			$worst = PHP_INT_MAX; $worst_at = '';
			for ($noon = gmmktime(12, 0, 0, 1, 1, 2007); $noon < gmmktime(0, 0, 0, 12, 30, 2034); $noon += 86400) {
				$midnight = MarketSessions::dayStart($noon + 18000);
				foreach (array(MarketSessions::PRE_OPEN - 1, MarketSessions::OPEN - 1, 50000) as $time) {
					$to = $midnight + $time;
					$from = Markets::reachFor((string)$interval, $count, $to, $extended);
					$a = $at($from); $b = $at($to);
					if ($interval === 'D') {   // one bar, stamped 09:30
						$has = $before[$b + 1] - $before[$a];
						if ($days[$a][0] + MarketSessions::OPEN < $from) $has--;
						if ($days[$b][0] + MarketSessions::OPEN > $to) $has--;
					} else {
						$has = $before[$b] - $before[$a + 1] + $bars_in_day($days[$a], $step, $extended, $from, PHP_INT_MAX)
							+ $bars_in_day($days[$b], $step, $extended, 0, $to);
					}
					if ($has - $count < $worst) { $worst = $has - $count; $worst_at = gmdate('Y-m-d H:i', $to) . " holds $has"; }
				}
			}
			check($worst >= 0, $count . ' bars of ' . $interval . ($extended ? ' with extended hours' : ''), $worst_at);
		}
	}
}

harness_finish();
