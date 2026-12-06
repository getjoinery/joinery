<?php
/**
 * SampleMarketSource — made-up prices that need no account and no stored data.
 *
 * What a member sees before connecting a brokerage account, and what the tests
 * run against. A symbol's price at any instant is a pure function of the symbol
 * and the time: several layers of smooth noise, each on its own time scale,
 * added in log space. The same request therefore returns the same bars in any
 * process, bars of different intervals agree with each other where they meet
 * (a 5-minute bar opens where its first 1-minute bar opens), and "now" is the
 * real clock, so the newest bar moves and the live loop has something to show.
 *
 * None of it is a real price. The page marks it DEMO.
 *
 * @version 1.1.0 - minuteReachDays()
 * @version 1.0.0
 */

class SampleMarketSource implements MarketDataSource {

	/** Noise layers: [period in seconds, size in log-price]. */
	const LAYERS = array(
		array(15,       0.00025),
		array(60,       0.0005),
		array(300,      0.0011),
		array(1800,     0.0028),
		array(7200,     0.0055),
		array(86400,    0.014),
		array(604800,   0.035),
		array(7776000,  0.11),
	);

	/** The most bars one call returns (the newest are kept). */
	const MAX_BARS = 6000;

	/** A fixed "now", for tests; null uses the clock. */
	private $now;

	public function __construct(?int $now = null) {
		$this->now = $now;
	}

	public static function key(): string { return 'sample'; }
	public static function label(): string { return 'Demo data'; }

	/** Made-up bars are never kept. */
	public static function minuteReachDays(): ?int { return null; }

	private function now(): int {
		return $this->now !== null ? $this->now : time();
	}

	// ------------------------------------------------------------------
	// The price function
	// ------------------------------------------------------------------

	/** A repeatable number in [-1, 1] for a symbol, a layer and a lattice point. */
	private static function unit(string $symbol, int $layer, int $i): float {
		return (crc32($symbol . '|' . $layer . '|' . $i) / 2147483647.5) - 1.0;
	}

	/** The symbol's price at an instant. */
	public static function priceAt(string $symbol, int $ts): float {
		$base = 20 + (crc32('base|' . $symbol) % 48000) / 100.0;
		$log = 0.0;
		foreach (self::LAYERS as $k => $layer) {
			$x = $ts / $layer[0];
			$i = (int)floor($x);
			$f = $x - $i;
			$f = $f * $f * (3 - 2 * $f);
			$a = self::unit($symbol, $k, $i);
			$b = self::unit($symbol, $k, $i + 1);
			$log += $layer[1] * ($a + ($b - $a) * $f);
		}
		return round($base * exp($log), 2);
	}

	/** Shares traded in one minute starting at $ts: busier at the open and close, thin outside regular hours. */
	private static function minuteVolume(string $symbol, int $ts): int {
		$day = MarketSessions::dayStart($ts);
		$s = $ts - $day;
		$scale = 800 + (crc32('vol|' . $symbol) % 9000);
		if ($s >= MarketSessions::OPEN && $s < MarketSessions::CLOSE) {
			$x = ($s - MarketSessions::OPEN) / (MarketSessions::CLOSE - MarketSessions::OPEN);
			$shape = 1.0 + 3.2 * pow(2 * $x - 1, 4);
		} else {
			$shape = 0.06;
		}
		$jitter = 0.4 + 1.2 * ((crc32('v|' . $symbol . '|' . intdiv($ts, 60)) % 1000) / 1000.0);
		return (int)round($scale * $shape * $jitter);
	}

	/** One bar over [$start, $end), priced up to $until (for the bar still forming). */
	private function bar(string $symbol, int $start, int $end, int $until): array {
		$stop = min($end, $until);
		$open = self::priceAt($symbol, $start);
		$high = $open;
		$low = $open;
		$span = max(1, $stop - $start);
		$step = max(15, (int)ceil($span / 48 / 15) * 15);
		for ($t = $start + $step; $t < $stop; $t += $step) {
			$p = self::priceAt($symbol, $t);
			if ($p > $high) $high = $p;
			if ($p < $low) $low = $p;
		}
		$close = self::priceAt($symbol, $stop);
		$high = max($high, $close);
		$low = min($low, $close);

		$volume = 0;
		$minutes = max(1, (int)ceil($span / 60));
		if ($minutes <= 30) {
			for ($t = $start; $t < $stop; $t += 60) {
				$volume += self::minuteVolume($symbol, $t);
			}
		} else {
			// A long bar: sample 30 minutes across it and scale up.
			$every = $span / 30;
			for ($n = 0; $n < 30; $n++) {
				$volume += self::minuteVolume($symbol, (int)($start + $n * $every));
			}
			$volume = (int)round($volume * $minutes / 30);
		}
		return array($start, $open, $high, $low, $close, $volume);
	}

	// ------------------------------------------------------------------
	// MarketDataSource
	// ------------------------------------------------------------------

	public function bars(string $symbol, string $interval, int $from, int $to, bool $extended): array {
		$now = $this->now();
		$to = min($to, $now);
		if ($to < $from) {
			return array();
		}
		$out = array();
		$day = MarketSessions::dayStart($to);
		if (!MarketSessions::isTradingDay($day)) {
			$day = MarketSessions::previousTradingDay($day);
		}

		if ($interval === 'D' || $interval === 'W') {
			// Daily bars, newest first. A week needs all of its days, so a
			// weekly request reaches one week further back than asked.
			$reach = $interval === 'W' ? $from - 7 * 86400 : $from;
			$days = array();
			while (count($days) < self::MAX_BARS) {
				$open = $day + MarketSessions::OPEN;
				if ($open < $reach) {
					break;
				}
				if ($open <= $to) {
					$days[] = array($day, $this->bar($symbol, $open, $day + MarketSessions::CLOSE, $now));
				}
				$day = MarketSessions::previousTradingDay($day);
			}
			$days = array_reverse($days);
			if ($interval === 'D') {
				return array_map(function ($d) { return $d[1]; }, $days);
			}
			$weeks = array();
			foreach ($days as $d) {
				$key = self::weekKey($d[0]);
				$bar = $d[1];
				if (!isset($weeks[$key])) {
					$weeks[$key] = $bar;
				} else {
					$w = $weeks[$key];
					$weeks[$key] = array($w[0], $w[1], max($w[2], $bar[2]), min($w[3], $bar[3]), $bar[4], $w[5] + $bar[5]);
				}
			}
			$out = array();
			foreach ($weeks as $bar) {
				if ($bar[0] >= $from) {
					$out[] = $bar;
				}
			}
			return $out;
		}

		$seconds = MarketSessions::INTERVAL_SECONDS[$interval] ?? 0;
		if (!$seconds) {
			throw new MarketSourceException(MarketSourceException::UNAVAILABLE, 'Unknown interval.');
		}
		$first = $extended ? MarketSessions::PRE_OPEN : MarketSessions::OPEN;
		$last  = $extended ? MarketSessions::POST_CLOSE : MarketSessions::CLOSE;
		while (count($out) < self::MAX_BARS && $day + $last > $from) {
			// Newest bar of the day first.
			for ($s = $last - $seconds; $s >= $first; $s -= $seconds) {
				$t = $day + $s;
				if ($t > $to) continue;
				if ($t < $from) break;
				$out[] = $this->bar($symbol, $t, $t + $seconds, $now);
				if (count($out) >= self::MAX_BARS) break;
			}
			$day = MarketSessions::previousTradingDay($day);
		}
		return array_reverse($out);
	}

	/** A value shared by the trading days of one week. */
	private static function weekKey(int $day_start): int {
		$dow = (int)gmdate('w', $day_start + MarketSessions::offset($day_start + 43200));
		return (int)gmdate('Ymd', $day_start + MarketSessions::offset($day_start + 43200) - ($dow - 1) * 86400);
	}

	public function quotes(array $symbols): array {
		$now = $this->now();
		$out = array();
		foreach ($symbols as $symbol) {
			$symbol = (string)$symbol;
			// The trading day the newest price belongs to.
			$day = MarketSessions::dayStart($now);
			if (!MarketSessions::isTradingDay($day) || $now < $day + MarketSessions::PRE_OPEN) {
				$day = MarketSessions::previousTradingDay($day);
			}
			$open  = $day + MarketSessions::OPEN;
			$close = $day + MarketSessions::CLOSE;
			$newest = min($now, $day + MarketSessions::POST_CLOSE);

			if ($now < $open) {
				// Pre-market: the last regular price is the day before's close.
				$prior = MarketSessions::previousTradingDay($day);
				$last = self::priceAt($symbol, $prior + MarketSessions::CLOSE);
				$prev_close = self::priceAt($symbol, MarketSessions::previousTradingDay($prior) + MarketSessions::CLOSE);
				$ext_last = self::priceAt($symbol, $newest);
			} else {
				$last = self::priceAt($symbol, min($newest, $close));
				$prev_close = self::priceAt($symbol, MarketSessions::previousTradingDay($day) + MarketSessions::CLOSE);
				$ext_last = $newest > $close ? self::priceAt($symbol, $newest) : null;
			}

			$volume = 0;
			for ($t = $day + MarketSessions::PRE_OPEN; $t < $newest; $t += 60) {
				$volume += self::minuteVolume($symbol, $t);
			}

			$out[$symbol] = array(
				'last'           => $last,
				'prev_close'     => $prev_close,
				'change'         => round($last - $prev_close, 2),
				'change_pct'     => $prev_close > 0 ? round(($last - $prev_close) / $prev_close * 100, 2) : 0.0,
				'day_volume'     => $volume,
				'time'           => $newest,
				'ext_last'       => $ext_last,
				'ext_change_pct' => ($ext_last !== null && $last > 0) ? round(($ext_last - $last) / $last * 100, 2) : null,
				'name'           => 'Demo ' . $symbol,
				'kind'           => 'equity',
			);
		}
		return $out;
	}
}
