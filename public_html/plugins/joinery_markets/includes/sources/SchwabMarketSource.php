<?php
/**
 * SchwabMarketSource — prices from a member's Charles Schwab account.
 *
 * Two calls, both carrying the member's access token as a bearer:
 *
 *   GET {BASE}/pricehistory   one symbol's bars
 *   GET {BASE}/quotes         current prices for a list of symbols
 *
 * This class only asks and translates: it is handed a token that is already
 * fresh (MarketConnections::accessToken) and turns Schwab's answers into the
 * plugin's own bar and quote shapes. What Schwab answers with is described in
 * the comments beside each translation.
 *
 * A failure is one MarketSourceException:
 *   401            reconnect    the token was not accepted
 *   429            slow_down    Schwab's rate limit
 *   400, 404       no_history   Schwab does not chart this symbol
 *   anything else  unavailable
 *
 * @version 1.0.0
 */

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;

class SchwabMarketSource implements MarketDataSource {

	const BASE = 'https://api.schwabapi.com/marketdata/v1';

	/** Schwab's name for each interval: [frequencyType, frequency, periodType]. */
	const FREQUENCIES = array(
		'1m'  => array('minute', 1, 'day'),
		'5m'  => array('minute', 5, 'day'),
		'15m' => array('minute', 15, 'day'),
		'30m' => array('minute', 30, 'day'),
		'D'   => array('daily', 1, 'year'),
		'W'   => array('weekly', 1, 'year'),
	);

	/** @var string */
	private $access_token;
	/** @var Client */
	private $http;
	/** @var int|null a fixed clock, for tests */
	private $now;

	public function __construct(string $access_token, ?Client $http = null, ?int $now = null) {
		require_once(PathHelper::getComposerAutoloadPath());
		$this->access_token = $access_token;
		$this->http = $http ?: new Client(array('timeout' => 15, 'connect_timeout' => 5));
		$this->now = $now;
	}

	public static function key(): string { return 'schwab'; }
	public static function label(): string { return 'Charles Schwab'; }

	// ------------------------------------------------------------------
	// MarketDataSource
	// ------------------------------------------------------------------

	public function bars(string $symbol, string $interval, int $from, int $to, bool $extended): array {
		if (!isset(self::FREQUENCIES[$interval])) {
			throw new MarketSourceException(MarketSourceException::UNAVAILABLE, 'Unknown interval.');
		}
		if ($to < $from) {
			return array();
		}
		list($frequency_type, $frequency, $period_type) = self::FREQUENCIES[$interval];
		// Times go and come back as epoch milliseconds.
		$data = $this->get('/pricehistory', array(
			'symbol'                => $symbol,
			'periodType'            => $period_type,
			'frequencyType'         => $frequency_type,
			'frequency'             => $frequency,
			'startDate'             => $from * 1000,
			'endDate'               => $to * 1000,
			'needExtendedHoursData' => $extended ? 'true' : 'false',
			'needPreviousClose'     => 'false',
		));

		// { "symbol": "SPY", "empty": false,
		//   "candles": [ { "open":..,"high":..,"low":..,"close":..,"volume":..,"datetime": <ms> }, ... ] }
		$out = array();
		foreach ((array)($data['candles'] ?? array()) as $candle) {
			if (!is_array($candle) || !isset($candle['datetime'], $candle['open'], $candle['high'], $candle['low'], $candle['close'])) {
				continue;
			}
			$t = (int)floor($candle['datetime'] / 1000);
			if ($interval === 'D' || $interval === 'W') {
				// A daily or weekly candle is stamped at the start of its day.
				// The plugin stamps one at 09:30 New York on its trading day.
				$day = MarketSessions::dayStart($t);
				if (!MarketSessions::isTradingDay($day)) {
					$day = MarketSessions::nextTradingDay($day);
				}
				$t = $day + MarketSessions::OPEN;
			} else {
				$session = MarketSessions::sessionAt($t);
				if ($session === 'closed' || (!$extended && $session !== 'regular')) {
					continue;
				}
			}
			if ($t < $from || $t > $to) {
				continue;
			}
			$out[$t] = array($t, (float)$candle['open'], (float)$candle['high'], (float)$candle['low'],
				(float)$candle['close'], (float)($candle['volume'] ?? 0));
		}
		ksort($out);
		return array_values($out);
	}

	public function quotes(array $symbols): array {
		if (!$symbols) {
			return array();
		}
		$data = $this->get('/quotes', array(
			'symbols'    => implode(',', $symbols),
			'fields'     => 'quote,reference,regular',
			'indicative' => 'false',
		));
		$now = $this->now ?? time();
		$in_regular = MarketSessions::sessionAt($now) === 'regular';

		// { "SPY": { "assetMainType": "EQUITY", "symbol": "SPY",
		//     "quote":     { "lastPrice", "closePrice", "netChange", "netPercentChange", "totalVolume", "quoteTime" <ms>, "tradeTime" <ms> },
		//     "regular":   { "regularMarketLastPrice", "regularMarketNetChange", "regularMarketPercentChange" },
		//     "reference": { "description" } },
		//   "errors": { "invalidSymbols": [ ... ] } }
		$out = array();
		foreach ($symbols as $symbol) {
			$row = $data[$symbol] ?? null;
			if (!is_array($row) || !is_array($row['quote'] ?? null)) {
				continue;
			}
			$q = $row['quote'];
			$regular = is_array($row['regular'] ?? null) ? $row['regular'] : array();
			$latest = self::number($q['lastPrice'] ?? ($q['mark'] ?? null));
			$prev_close = self::number($q['closePrice'] ?? null);
			$regular_last = self::number($regular['regularMarketLastPrice'] ?? null);

			// Outside the regular session Schwab's main price keeps moving while
			// its regular-session price stands still. The plugin's quote keeps
			// the two apart: `last` is the regular session's, `ext_last` the move since.
			$last = $latest;
			$ext_last = null;
			if (!$in_regular && $regular_last !== null && $latest !== null) {
				$last = $regular_last;
				$ext_last = $latest;
			}
			if ($last === null) {
				continue;
			}
			$change = ($prev_close !== null) ? $last - $prev_close : self::number($q['netChange'] ?? null);
			$time_ms = $q['tradeTime'] ?? ($q['quoteTime'] ?? null);
			$out[$symbol] = array(
				'last'           => round($last, 4),
				'prev_close'     => $prev_close,
				'change'         => $change !== null ? round($change, 4) : null,
				'change_pct'     => ($change !== null && $prev_close) ? round($change / $prev_close * 100, 4) : null,
				'day_volume'     => (int)($q['totalVolume'] ?? 0),
				'time'           => $time_ms ? (int)floor($time_ms / 1000) : $now,
				'ext_last'       => $ext_last !== null ? round($ext_last, 4) : null,
				'ext_change_pct' => ($ext_last !== null && $last) ? round(($ext_last - $last) / $last * 100, 4) : null,
				'name'           => (string)($row['reference']['description'] ?? $symbol),
				'kind'           => strtolower((string)($row['assetMainType'] ?? 'equity')),
			);
		}
		return $out;
	}

	// ------------------------------------------------------------------

	private static function number($value): ?float {
		return is_numeric($value) ? (float)$value : null;
	}

	/** One GET, decoded. @throws MarketSourceException */
	private function get(string $path, array $query): array {
		try {
			$response = $this->http->request('GET', self::BASE . $path, array(
				'query'       => $query,
				'headers'     => array('Authorization' => 'Bearer ' . $this->access_token, 'Accept' => 'application/json'),
				'http_errors' => true,
			));
		} catch (ConnectException $e) {
			throw new MarketSourceException(MarketSourceException::UNAVAILABLE, 'Schwab could not be reached.');
		} catch (RequestException $e) {
			$status = $e->getResponse() ? $e->getResponse()->getStatusCode() : 0;
			if ($status === 401) {
				throw new MarketSourceException(MarketSourceException::RECONNECT, 'Schwab did not accept the sign-in.');
			}
			if ($status === 429) {
				throw new MarketSourceException(MarketSourceException::SLOW_DOWN, 'Schwab asked for fewer requests.');
			}
			if ($status === 400 || $status === 404) {
				throw new MarketSourceException(MarketSourceException::NO_HISTORY, 'Schwab has nothing for this symbol.');
			}
			throw new MarketSourceException(MarketSourceException::UNAVAILABLE, 'Schwab answered with status ' . $status . '.');
		}
		$data = json_decode((string)$response->getBody(), true);
		if (!is_array($data)) {
			throw new MarketSourceException(MarketSourceException::UNAVAILABLE, 'Schwab sent something that is not JSON.');
		}
		return $data;
	}
}
