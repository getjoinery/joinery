<?php
/**
 * Markets — the plugin's shared rules: who may use it, what a symbol looks
 * like, which price source answers for a member, and the checks on what a
 * member saves.
 *
 * @version 1.3.4 - reachFor() allows for exchange holidays, short days and an early start
 * @version 1.3.3 - drawings of any number of points, a point's place within its bar, the closed switch
 * @version 1.3.2 - Elliott wave degree
 * @version 1.3.1 - number settings for the forecasting tools
 * @version 1.3.0 - drawing kinds from MarketDrawing::KINDS; levels and switches in a drawing's style
 * @version 1.2.0 - CONNECTED_SOURCE
 * @version 1.1.0
 */

/** A refusal with a message the member can read. */
class MarketsRefusal extends Exception {}

class Markets {

	const SYMBOL_PATTERN = '/^[A-Za-z0-9.$\/^:_-]{1,32}$/';
	const MAX_LAYOUT_BYTES = 65536;
	const MAX_WATCHLIST = 50;
	const MAX_DRAWINGS_PER_SYMBOL = 500;
	const MAX_BARS = 5000;
	const DEFAULT_BARS = 1500;

	/** The source a member's brokerage connection (MarketConnections::SOURCE) answers through. */
	const CONNECTED_SOURCE = 'SchwabMarketSource';

	/**
	 * The signed-in member's id.
	 *
	 * @throws MarketsRefusal when nobody is signed in or the feature is off
	 */
	public static function requireMember(): int {
		$user_id = (int)SessionControl::get_instance()->get_user_id();
		if (!$user_id) {
			throw new MarketsRefusal('Sign in required.');
		}
		if (!Globalvars::get_instance()->get_setting('joinery_markets_active', true, true)) {
			throw new MarketsRefusal('Markets is turned off on this site.');
		}
		return $user_id;
	}

	/** Seconds between live price requests, never under 2. Matches plugin.json's default. */
	public static function pollSeconds(): int {
		$value = (int)Globalvars::get_instance()->get_setting('joinery_markets_poll_seconds', true, true);
		return max(2, $value ?: 3);
	}

	/** What the page's script needs to know about this site. */
	public static function clientSettings(): array {
		return array(
			'poll_seconds'  => self::pollSeconds(),
			'max_watchlist' => self::MAX_WATCHLIST,
			'max_bars'      => self::MAX_BARS,
		);
	}

	/**
	 * A symbol as typed, upper-cased.
	 *
	 * @throws MarketsRefusal when it is not a symbol
	 */
	public static function symbol($value): string {
		$symbol = strtoupper(trim((string)$value));
		if (!preg_match(self::SYMBOL_PATTERN, $symbol)) {
			throw new MarketsRefusal('That is not a symbol.');
		}
		return $symbol;
	}

	/** @throws MarketsRefusal */
	public static function interval($value): string {
		$interval = (string)$value;
		if (!in_array($interval, MarketSessions::INTERVALS, true)) {
			throw new MarketsRefusal('Unknown interval.');
		}
		return $interval;
	}

	/**
	 * The price source that answers for a member: their connected account's,
	 * or demo data when they have none.
	 *
	 * @throws MarketSourceException with reason 'reconnect' when their sign-in has lapsed
	 */
	public static function sourceFor(int $user_id): MarketDataSource {
		$row = MarketConnections::usable($user_id);
		if ($row === null) {
			return new SampleMarketSource();
		}
		$class = self::CONNECTED_SOURCE;
		return new $class(MarketConnections::accessToken($row));
	}

	/** Is this source's data made up? */
	public static function isDemo(MarketDataSource $source): bool {
		return $source::key() === SampleMarketSource::key();
	}

	/** What the page shows about the member's connection. */
	public static function connectionState(int $user_id): array {
		return MarketConnections::state($user_id);
	}

	/**
	 * How far back to ask a source for, to be sure of $count bars ending at $to
	 * from a symbol that trades in every one of them. Generous on purpose:
	 * nights, weekends and holidays hold no bars, and the answer is trimmed to
	 * the newest $count.
	 */
	public static function reachFor(string $interval, int $count, int $to, bool $extended): int {
		if ($interval === 'W') {
			return $to - ($count + 2) * 7 * 86400;
		}
		if ($interval === 'D') {
			return $to - self::calendarDays($count) * 86400;
		}
		$seconds = MarketSessions::INTERVAL_SECONDS[$interval];
		$session = $extended
			? MarketSessions::POST_CLOSE - MarketSessions::PRE_OPEN
			: MarketSessions::CLOSE - MarketSessions::OPEN;
		$per_day = max(1, intdiv($session, $seconds));
		return $to - self::calendarDays((int)ceil($count / $per_day)) * 86400;
	}

	/**
	 * Calendar days sure to hold $trading_days whole ones before the day they
	 * end on, which may itself be too young to have a bar. An exchange year has
	 * about 252 trading days; counting on 250 pays for its half days, and the
	 * ten on top for the weeks where holidays, a weekend and a day of mourning
	 * fall together (markets_reach_test tries every day of 28 years).
	 */
	private static function calendarDays(int $trading_days): int {
		return (int)ceil($trading_days * 365 / 250) + 10;
	}

	// ------------------------------------------------------------------
	// What a member saves
	// ------------------------------------------------------------------

	/** @throws MarketsRefusal */
	public static function cleanLayout($layout): array {
		if (!is_array($layout)) {
			throw new MarketsRefusal('The layout is not readable.');
		}
		if (strlen((string)json_encode($layout)) > self::MAX_LAYOUT_BYTES) {
			throw new MarketsRefusal('The layout is too large to save.');
		}
		return $layout;
	}

	/** An ordered list of distinct symbols. @throws MarketsRefusal */
	public static function cleanWatchlist($list): array {
		if (!is_array($list)) {
			throw new MarketsRefusal('The watchlist is not readable.');
		}
		$out = array();
		foreach ($list as $value) {
			$symbol = self::symbol($value);
			$out[$symbol] = $symbol;
		}
		if (count($out) > self::MAX_WATCHLIST) {
			throw new MarketsRefusal('A watchlist holds at most ' . self::MAX_WATCHLIST . ' symbols.');
		}
		return array_values($out);
	}

	/**
	 * A drawing's anchors: as many as its kind takes (MarketDrawing::KINDS;
	 * 0 is two up to MAX_POINTS), each a time and a price, except the
	 * horizontal line's one price. A point may say where it sits within its
	 * bar, f, from -0.5 to 0.5.
	 *
	 * @throws MarketsRefusal
	 */
	public static function cleanPoints(string $kind, $points): array {
		$need = MarketDrawing::KINDS[$kind] ?? null;
		if ($need === null || !is_array($points)) {
			throw new MarketsRefusal('That drawing is not complete.');
		}
		$count = count($points);
		if ($need === 0 ? ($count < 2 || $count > MarketDrawing::MAX_POINTS) : $count !== $need) {
			throw new MarketsRefusal('That drawing is not complete.');
		}
		$out = array();
		foreach (array_values($points) as $point) {
			if (!is_array($point) || !isset($point['p']) || !is_numeric($point['p']) || !is_finite((float)$point['p'])) {
				throw new MarketsRefusal('That drawing is not complete.');
			}
			if ($kind === 'hline') {
				$out[] = array('p' => (float)$point['p']);
				continue;
			}
			if (!isset($point['t']) || !is_numeric($point['t']) || (int)$point['t'] <= 0) {
				throw new MarketsRefusal('That drawing is not complete.');
			}
			$clean = array('t' => (int)$point['t'], 'p' => (float)$point['p']);
			if (isset($point['f']) && is_numeric($point['f']) && (float)$point['f'] != 0.0) {
				$clean['f'] = max(-0.5, min(0.5, (float)$point['f']));
			}
			$out[] = $clean;
		}
		return $out;
	}

	/** Style switches a drawing may carry; each is kept as true or false. */
	const STYLE_FLAGS = array('extend_left', 'extend_right', 'fill', 'mid', 'reverse', 'labels', 'prices', 'grid', 'fans', 'arcs', 'full', 'mirror', 'flip', 'closed');

	/** The Elliott wave degrees a wave's labels may be written at. */
	const WAVE_DEGREES = array('cycle', 'primary', 'intermediate', 'minor', 'minute', 'minuette');

	/** Number settings a drawing may carry, each held between its limits: [low, high, whole number]. */
	const STYLE_NUMBERS = array(
		'upper' => array(0.0, 10.0, false), 'lower' => array(0.0, 10.0, false), 'account' => array(0.0, 1e12, false),
		'risk' => array(0.0, 100.0, false), 'rows' => array(5, 500, true), 'va' => array(1, 100, true),
	);

	/** The most levels one list may hold. */
	const MAX_LEVELS = 30;

	/** A drawing's style, reduced to the keys and values the page understands. */
	public static function cleanStyle($style): array {
		$style = is_array($style) ? $style : array();
		$out = array();
		if (isset($style['color']) && self::isColor($style['color'])) {
			$out['color'] = (string)$style['color'];
		}
		if (isset($style['width']) && is_numeric($style['width'])) {
			// Up to the highlighter's widest stroke.
			$out['width'] = max(1, min(40, (int)$style['width']));
		}
		if (isset($style['dash']) && in_array($style['dash'], array('solid', 'dash', 'dot'), true)) {
			$out['dash'] = $style['dash'];
		}
		foreach (self::STYLE_FLAGS as $flag) {
			if (isset($style[$flag])) {
				$out[$flag] = filter_var($style[$flag], FILTER_VALIDATE_BOOLEAN);
			}
		}
		foreach (self::STYLE_NUMBERS as $key => $limits) {
			if (isset($style[$key]) && is_numeric($style[$key]) && is_finite((float)$style[$key])) {
				$value = max($limits[0], min($limits[1], (float)$style[$key]));
				$out[$key] = $limits[2] ? (int)round($value) : $value;
			}
		}
		if (isset($style['ratio']) && is_numeric($style['ratio']) && (float)$style['ratio'] > 0 && is_finite((float)$style['ratio'])) {
			$out['ratio'] = (float)$style['ratio'];
		}
		foreach (array('levels', 'tlevels') as $key) {
			if (isset($style[$key]) && is_array($style[$key])) {
				$levels = array();
				foreach (array_values($style[$key]) as $level) {
					if (count($levels) >= self::MAX_LEVELS) {
						break;
					}
					if (!is_array($level) || !isset($level['v']) || !is_numeric($level['v']) || !is_finite((float)$level['v'])) {
						continue;
					}
					$levels[] = array(
						'v'  => max(-100.0, min(100.0, (float)$level['v'])),
						'on' => filter_var($level['on'] ?? false, FILTER_VALIDATE_BOOLEAN),
						'c'  => isset($level['c']) && self::isColor($level['c']) ? (string)$level['c'] : '#787b86',
					);
				}
				$out[$key] = $levels;
			}
		}
		if (isset($style['degree']) && in_array($style['degree'], self::WAVE_DEGREES, true)) {
			$out['degree'] = $style['degree'];
		}
		if (isset($style['text']) && is_string($style['text']) && $style['text'] !== '') {
			$out['text'] = mb_substr($style['text'], 0, 80);
		}
		return $out;
	}

	private static function isColor($value): bool {
		return is_string($value) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $value) === 1;
	}

	/** A member's own drawing, or a refusal that reads the same as "no such drawing". @throws MarketsRefusal */
	public static function drawingFor($id, int $user_id): MarketDrawing {
		$rows = new MultiMarketDrawing(array('mkd_market_drawing_id' => (int)$id, 'mkd_usr_user_id' => $user_id, 'deleted' => FALSE));
		foreach ($rows as $row) {
			return $row;
		}
		throw new MarketsRefusal('Drawing not found.');
	}

	/** A member's drawings on a symbol, oldest first. */
	public static function drawingsFor(int $user_id, string $symbol): array {
		$rows = new MultiMarketDrawing(
			array('mkd_usr_user_id' => $user_id, 'mkd_symbol' => $symbol, 'deleted' => FALSE),
			array('mkd_market_drawing_id' => 'ASC')
		);
		$out = array();
		foreach ($rows as $row) {
			$out[] = $row->payload();
		}
		return $out;
	}
}
