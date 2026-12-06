<?php
/**
 * MarketDataSource — where prices come from.
 *
 * The chart, the API actions and the tests talk to prices through this one
 * interface and never learn which broker is behind it. A source that needs a
 * member's sign-in is constructed with that member's MarketConnection.
 *
 * A bar is [t, o, h, l, c, v]: t the bar's opening time in epoch seconds UTC.
 *   - intraday bars (1m 5m 15m 30m) open on the exchange's clock boundaries
 *   - a D bar's t is that day's regular open (09:30 exchange time) and covers
 *     the regular session only
 *   - a W bar's t is the regular open of the week's first trading day
 *
 * A quote:
 *   last            the last regular-session price
 *   prev_close      the previous trading day's regular close
 *   change          last - prev_close
 *   change_pct      that, as a percentage of prev_close
 *   day_volume      shares traded so far in the current exchange day
 *   time            when the newest price was made, epoch seconds
 *   ext_last        the current price while outside regular hours, else null
 *   ext_change_pct  ext_last against last, as a percentage, else null
 *   name            what the symbol is, for display
 *   kind            equity | etf | index | future | other
 *
 * A source fails with MarketSourceException, whose reason says what the caller
 * can do about it.
 *
 * @version 1.1.0 - minuteReachDays()
 * @version 1.0.0
 */

interface MarketDataSource {

	/** Stable key: 'sample', 'schwab', ... */
	public static function key(): string;

	/** Name shown to the member. */
	public static function label(): string;

	/**
	 * How many days back the source serves 1-minute bars, or null when its
	 * bars are not worth keeping (made up, or never out of reach). The
	 * MarketsSaveBars task keeps each finished day inside that reach, so the
	 * chart can scroll back past it.
	 */
	public static function minuteReachDays(): ?int;

	/**
	 * Bars with $from <= t <= $to, oldest first. $interval is one of
	 * MarketSessions::INTERVALS. $extended adds pre-market and after-hours bars
	 * to intraday intervals.
	 *
	 * @throws MarketSourceException
	 */
	public function bars(string $symbol, string $interval, int $from, int $to, bool $extended): array;

	/**
	 * [symbol => quote] for the symbols the source knows; an unknown symbol is
	 * left out.
	 *
	 * @throws MarketSourceException
	 */
	public function quotes(array $symbols): array;
}
