<?php
/**
 * MarketSessions — the US stock exchange's clock, as arithmetic.
 *
 * Everything in this plugin carries time as epoch seconds UTC. The exchange
 * keeps New York time, so "which trading day is this" and "is the market open"
 * need New York's offset, daylight saving included. US daylight saving runs
 * from 02:00 on the second Sunday of March to 02:00 on the first Sunday of
 * November; that rule is computed here with integer arithmetic, and
 * assets/js/markets-math.js carries the same rule so the page and the server
 * always agree.
 *
 * Sessions, in exchange time, Monday to Friday:
 *   pre      04:00 - 09:30
 *   regular  09:30 - 16:00
 *   post     16:00 - 20:00
 *
 * Holidays are not known here. A source simply has no bars for one.
 *
 * @version 1.0.0
 */

class MarketSessions {

	const PRE_OPEN  = 14400;  // 04:00, seconds after exchange midnight
	const OPEN      = 34200;  // 09:30
	const CLOSE     = 57600;  // 16:00
	const POST_CLOSE = 72000; // 20:00

	/** Seconds per bar for the intervals a source is asked for; D and W are not fixed-length. */
	const INTERVAL_SECONDS = array('1m' => 60, '5m' => 300, '15m' => 900, '30m' => 1800);
	const INTERVALS = array('1m', '5m', '15m', '30m', 'D', 'W');

	/** New York's offset from UTC at an instant, in seconds (-14400 or -18000). */
	public static function offset(int $ts): int {
		$year = (int)gmdate('Y', $ts);
		// Second Sunday of March, 02:00 standard time (07:00 UTC).
		$march1_dow = (int)gmdate('w', gmmktime(0, 0, 0, 3, 1, $year));
		$start_day = 1 + ((7 - $march1_dow) % 7) + 7;
		$start = gmmktime(7, 0, 0, 3, $start_day, $year);
		// First Sunday of November, 02:00 daylight time (06:00 UTC).
		$nov1_dow = (int)gmdate('w', gmmktime(0, 0, 0, 11, 1, $year));
		$end_day = 1 + ((7 - $nov1_dow) % 7);
		$end = gmmktime(6, 0, 0, 11, $end_day, $year);
		return ($ts >= $start && $ts < $end) ? -14400 : -18000;
	}

	/** The exchange day an instant falls on, as the epoch of that day's exchange midnight. */
	public static function dayStart(int $ts): int {
		$local = $ts + self::offset($ts);
		$midnight_local = $local - ($local % 86400);
		// The offset at midnight can differ from the offset at $ts on the two
		// changeover days (the change is at 02:00), so resolve it again there.
		$guess = $midnight_local - self::offset($ts);
		return $midnight_local - self::offset($guess);
	}

	/** Is this exchange day a weekday? ($day_start from dayStart()) */
	public static function isTradingDay(int $day_start): bool {
		$dow = (int)gmdate('w', $day_start + self::offset($day_start + 43200));
		return $dow >= 1 && $dow <= 5;
	}

	/** The exchange day before/after, skipping weekends. */
	public static function previousTradingDay(int $day_start): int {
		$d = $day_start;
		do {
			$d = self::dayStart($d - 43200);
		} while (!self::isTradingDay($d));
		return $d;
	}

	public static function nextTradingDay(int $day_start): int {
		$d = $day_start;
		do {
			$d = self::dayStart($d + 129600);
		} while (!self::isTradingDay($d));
		return $d;
	}

	/** 'pre' | 'regular' | 'post' | 'closed' for an instant. */
	public static function sessionAt(int $ts): string {
		$day = self::dayStart($ts);
		if (!self::isTradingDay($day)) {
			return 'closed';
		}
		$s = $ts - $day;
		if ($s >= self::OPEN && $s < self::CLOSE) return 'regular';
		if ($s >= self::PRE_OPEN && $s < self::OPEN) return 'pre';
		if ($s >= self::CLOSE && $s < self::POST_CLOSE) return 'post';
		return 'closed';
	}
}
