<?php
/**
 * MarketSavedBars — 1-minute bars past the price source's reach.
 *
 * A source serves 1-minute bars only so far back (minuteReachDays()). Two
 * halves meet here:
 *
 *   missingDays(), fill()  run by the MarketsSaveBars task: for one member
 *           and symbol, find every finished weekday inside the reach that is
 *           not kept yet, then fetch and keep them (MarketBarDay), a few days
 *           per request.
 *   bars()  run by markets_bars: whole days that are kept come from the
 *           table; the source is asked only from the first day that is not.
 *
 * A day is kept with every session (04:00-20:00 New York); bars() drops the
 * pre-market and after-hours bars when extended hours are off.
 *
 * @version 1.0.0
 */

class MarketSavedBars {

	const INTERVAL = '1m';

	/** Calendar days one request covers when filling: about 10 trading days, 9,600 bars. */
	const FILL_SPAN_DAYS = 14;

	/**
	 * Bars with $from <= t <= $to for a source that has a reach, oldest first,
	 * and whether kept days older than these exist. Asks for older kept days
	 * when the window holds fewer than $count, so a gap nobody kept is stepped
	 * over and the chart never asks twice for the same place.
	 *
	 * @return array{bars: array, older: bool}
	 * @throws MarketSourceException
	 */
	public static function bars(int $user_id, MarketDataSource $source, string $symbol, int $from, int $to, bool $extended, int $count, int $now): array {
		$key = $source::key();
		$reach_start = MarketSessions::dayStart($now - (int)$source::minuteReachDays() * 86400);
		$first_day = MarketSessions::dayStart($from);
		$last_day = MarketSessions::dayStart($to);
		$kept = MarketBarDay::barsFor($user_id, $key, $symbol, self::INTERVAL, $first_day, $last_day);

		// The source is asked from the first weekday in the window that is not
		// kept and that it can still serve, to the end.
		$live_from = null;
		$d = MarketSessions::isTradingDay($first_day) ? $first_day : MarketSessions::nextTradingDay($first_day);
		for (; $d <= $last_day; $d = MarketSessions::nextTradingDay($d)) {
			if (isset($kept[$d]) || $d < $reach_start) {
				continue;
			}
			$live_from = max($from, $d);
			break;
		}

		$out = array();
		foreach ($kept as $bars) {
			foreach (self::wanted($bars, $from, $live_from !== null ? $live_from - 1 : $to, $extended) as $bar) {
				$out[$bar[0]] = $bar;
			}
		}
		if ($live_from !== null) {
			foreach ($source->bars($symbol, self::INTERVAL, $live_from, $to, $extended) as $bar) {
				$out[$bar[0]] = $bar;
			}
		}
		ksort($out);

		// Short of $count at the edge of the source's reach: step back over days
		// nobody kept to the newest kept ones before the window. Inside the
		// reach the source has those days, and the page's next request gets them.
		$oldest_day = $first_day;
		if (count($out) < $count && $first_day <= $reach_start) {
			$per_day = $extended ? 960 : 390;
			$need = (int)ceil(($count - count($out)) / $per_day) + 1;
			$earlier = MarketBarDay::keptBefore($user_id, $key, $symbol, self::INTERVAL, $first_day, $need);
			foreach ($earlier as $day => $bars) {
				$oldest_day = min($oldest_day, $day);
				foreach (self::wanted($bars, 0, $from - 1, $extended) as $bar) {
					$out[$bar[0]] = $bar;
				}
			}
			ksort($out);
		}
		$older = (bool)MarketBarDay::keptBefore($user_id, $key, $symbol, self::INTERVAL, $oldest_day, 1);

		return array('bars' => array_values($out), 'older' => $older);
	}

	/**
	 * The finished weekdays inside a reach of $reach days that are not kept yet
	 * for this member and symbol, oldest first. Reads the table only.
	 */
	public static function missingDays(int $user_id, string $key, int $reach, string $symbol, int $now): array {
		$today = MarketSessions::dayStart($now);
		$oldest = MarketSessions::dayStart($now - $reach * 86400);
		if (!MarketSessions::isTradingDay($oldest)) {
			$oldest = MarketSessions::nextTradingDay($oldest);
		}
		$newest = MarketSessions::previousTradingDay($today);
		if ($newest < $oldest) {
			return array();
		}
		$kept = MarketBarDay::keptDays($user_id, $key, $symbol, self::INTERVAL, $oldest, $newest);
		$missing = array();
		for ($d = $oldest; $d <= $newest; $d = MarketSessions::nextTradingDay($d)) {
			if (!isset($kept[$d])) {
				$missing[] = $d;
			}
		}
		return $missing;
	}

	/**
	 * Fetch and keep the given days (from missingDays()), a few per request.
	 * $budget is how many requests this may still make; it is spent and left
	 * at what remains. $pause runs before each request.
	 *
	 * @return int days kept
	 * @throws MarketSourceException
	 */
	public static function fill(int $user_id, MarketDataSource $source, string $symbol, array $missing, int &$budget, callable $pause): int {
		$key = $source::key();
		$saved = 0;
		while ($missing && $budget > 0) {
			$chunk = array();
			foreach ($missing as $d) {
				if ($chunk && $d - $chunk[0] >= self::FILL_SPAN_DAYS * 86400) {
					break;
				}
				$chunk[] = $d;
			}
			$missing = array_slice($missing, count($chunk));
			$pause();
			$budget--;
			$first = $chunk[0];
			$last = $chunk[count($chunk) - 1];
			$by_day = array();
			foreach ($source->bars($symbol, self::INTERVAL, $first + MarketSessions::PRE_OPEN, $last + MarketSessions::POST_CLOSE - 1, true) as $bar) {
				$by_day[MarketSessions::dayStart($bar[0])][] = $bar;
			}
			// A weekday the source has nothing for, between days it does have
			// (a holiday), is kept empty so it is not asked for again. Empty
			// days before the first bar, with nothing kept before them either,
			// are not: the source's reach may have ended there, and they are
			// asked for again on the next run.
			$first_with_bars = $by_day ? min(array_keys($by_day)) : PHP_INT_MAX;
			if (MarketBarDay::keptBefore($user_id, $key, $symbol, self::INTERVAL, $first, 1)) {
				$first_with_bars = $first;
			}
			foreach ($chunk as $d) {
				if ($d < $first_with_bars) {
					continue;
				}
				if (MarketBarDay::keep($user_id, $key, $symbol, self::INTERVAL, $d, $by_day[$d] ?? array())) {
					$saved++;
				}
			}
		}
		return $saved;
	}

	/** The bars of one kept day inside [$from, $to], regular session only unless $extended. */
	private static function wanted(array $bars, int $from, int $to, bool $extended): array {
		$out = array();
		foreach ($bars as $bar) {
			if (!is_array($bar) || count($bar) < 6) {
				continue;
			}
			$t = (int)$bar[0];
			if ($t < $from || $t > $to) {
				continue;
			}
			if (!$extended && MarketSessions::sessionAt($t) !== 'regular') {
				continue;
			}
			$out[] = array($t, (float)$bar[1], (float)$bar[2], (float)$bar[3], (float)$bar[4], (float)$bar[5]);
		}
		return $out;
	}
}
