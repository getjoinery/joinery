<?php
/** @joinery-test
 * name: markets_schwab_source
 * tier: safe
 * parallel: true
 * env: any
 * covers: [plugins/joinery_markets/includes/sources/*.php, plugins/joinery_markets/includes/MarketSessions.php]
 */
/**
 * PURPOSE: Pins how the Charles Schwab driver asks for prices and how it
 * turns the answers into the chart's own bars and quotes. No request leaves
 * the box: the answers are canned, in the shape Schwab's market data API is
 * documented to give.
 *
 *   - bars: what is asked for (times in milliseconds, the interval's name,
 *     the extended-hours switch, the bearer token), and what comes back
 *     (seconds, oldest first, nothing outside the sessions asked for, daily
 *     bars stamped 09:30 on their trading day)
 *   - quotes: one per symbol Schwab knows; after the close the regular
 *     session's price and the extended-hours move are kept apart
 *   - each way Schwab can say no becomes the one reason the page acts on
 *
 * Run:  php plugins/joinery_markets/tests/markets_schwab_source_test.php
 *
 * @version 1.2
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;

/** A driver whose requests are answered from a list, and the list of what it asked. */
function schwab_source(array $responses, array &$asked, ?int $now = null): SchwabMarketSource {
	$stack = HandlerStack::create(new MockHandler($responses));
	$stack->push(Middleware::history($asked));
	return new SchwabMarketSource('tok-abc', new Client(array('handler' => $stack)), $now);
}

function schwab_json(array $body, int $status = 200): Response {
	return new Response($status, array('Content-Type' => 'application/json'), json_encode($body));
}

function schwab_reason(callable $fn): string {
	try {
		$fn();
	} catch (MarketSourceException $e) {
		return $e->reason();
	}
	return 'no failure';
}

// Thursday 3 Dec 2026 (New York is UTC-5).
$open = gmmktime(14, 30, 0, 12, 3, 2026);   // 09:30
$candle = function (int $t, float $o) {
	return array('open' => $o, 'high' => $o + 1, 'low' => $o - 1, 'close' => $o + 0.5, 'volume' => 1000, 'datetime' => $t * 1000);
};

// =====================================================================
section('Bars: what is asked');

$asked = array();
$source = schwab_source(array(schwab_json(array('symbol' => 'SPY', 'empty' => false, 'candles' => array(
	$candle($open + 300, 102.0),               // out of order on purpose
	$candle($open, 101.0),
	$candle($open - 1800, 100.0),              // 09:00, pre-market
	$candle($open + 6 * 3600 + 1800, 103.0),   // 16:00, after hours
	$candle($open - 6 * 3600, 99.0),           // 03:30, the exchange is closed
	array('datetime' => ($open + 600) * 1000), // a candle with no prices
)))), $asked);
$bars = $source->bars('SPY', '5m', $open - 86400, $open + 86400, true);
$request = $asked[0]['request'];
parse_str($request->getUri()->getQuery(), $query);
check($request->getMethod() === 'GET' && (string)$request->getUri()->withQuery('') === 'https://api.schwabapi.com/marketdata/v1/pricehistory', 'Bars come from the price history address', (string)$request->getUri()->withQuery(''));
check($request->getHeaderLine('Authorization') === 'Bearer tok-abc', 'The member\'s token goes as a bearer');
check(($query['symbol'] ?? '') === 'SPY' && ($query['frequencyType'] ?? '') === 'minute' && ($query['frequency'] ?? '') === '5' && ($query['periodType'] ?? '') === 'day', 'Five-minute bars are asked for as minute, 5', json_encode($query));
check(($query['startDate'] ?? '') === (string)(($open - 86400) * 1000) && ($query['endDate'] ?? '') === (string)(($open + 86400) * 1000), 'The time range goes in milliseconds', json_encode(array($query['startDate'] ?? null, $query['endDate'] ?? null)));
check(($query['needExtendedHoursData'] ?? '') === 'true', 'Extended hours are asked for when wanted');

// =====================================================================
section('Bars: what comes back');

check(array_column($bars, 0) === array($open - 1800, $open, $open + 300, $open + 6 * 3600 + 1800), 'Bars are in seconds, oldest first, without the one from a closed hour or the one with no prices', json_encode(array_column($bars, 0)));
check($bars[1] === array($open, 101.0, 102.0, 100.0, 101.5, 1000.0), 'A bar is time, open, high, low, close, volume', json_encode($bars[1]));

$asked = array();
$source = schwab_source(array(schwab_json(array('candles' => array($candle($open - 1800, 100.0), $candle($open, 101.0), $candle($open + 6 * 3600 + 1800, 103.0))))), $asked);
$regular = $source->bars('SPY', '1m', $open - 86400, $open + 86400, false);
parse_str($asked[0]['request']->getUri()->getQuery(), $query);
check(($query['needExtendedHoursData'] ?? '') === 'false' && array_column($regular, 0) === array($open), 'With extended hours off, they are not asked for and none are kept', json_encode(array_column($regular, 0)));

$asked = array();
$midnight_central = gmmktime(6, 0, 0, 12, 3, 2026);
$source = schwab_source(array(schwab_json(array('candles' => array($candle($midnight_central - 86400, 400.0), $candle($midnight_central, 401.0))))), $asked);
$daily = $source->bars('SPY', 'D', $open - 10 * 86400, $open + 86400, false);
parse_str($asked[0]['request']->getUri()->getQuery(), $query);
check(($query['frequencyType'] ?? '') === 'daily' && ($query['periodType'] ?? '') === 'year', 'Daily bars are asked for as daily', json_encode($query));
check(array_column($daily, 0) === array($open - 86400, $open), 'A daily bar is stamped 09:30 New York on its trading day', json_encode(array_column($daily, 0)));

$asked = array();
$source = schwab_source(array(schwab_json(array('candles' => array($candle(gmmktime(6, 0, 0, 11, 30, 2026), 400.0))))), $asked);
$weekly = $source->bars('SPY', 'W', $open - 30 * 86400, $open + 86400, false);
parse_str($asked[0]['request']->getUri()->getQuery(), $query);
check(($query['frequencyType'] ?? '') === 'weekly' && array_column($weekly, 0) === array(gmmktime(14, 30, 0, 11, 30, 2026)), 'A weekly bar is stamped 09:30 on its Monday', json_encode(array_column($weekly, 0)));

$asked = array();
$source = schwab_source(array(schwab_json(array('symbol' => 'SPY', 'empty' => true, 'candles' => array()))), $asked);
check($source->bars('SPY', '1m', $open, $open + 60, true) === array(), 'No candles is no bars, not a failure');
$asked = array();
$source = schwab_source(array(), $asked);
check($source->bars('SPY', '1m', $open, $open - 60, true) === array() && count($asked) === 0, 'A range that ends before it starts asks nothing');

// =====================================================================
section('Quotes');

$quote_body = array(
	'SPY' => array('assetMainType' => 'EQUITY', 'symbol' => 'SPY',
		'quote' => array('lastPrice' => 601.50, 'closePrice' => 595.00, 'netChange' => 6.50, 'netPercentChange' => 1.09, 'totalVolume' => 41000000, 'quoteTime' => ($open + 3600) * 1000, 'tradeTime' => ($open + 3590) * 1000),
		'regular' => array('regularMarketLastPrice' => 600.00, 'regularMarketNetChange' => 5.00, 'regularMarketPercentChange' => 0.84),
		'reference' => array('description' => 'SPDR S&P 500 ETF')),
	'$VIX' => array('assetMainType' => 'INDEX', 'symbol' => '$VIX',
		'quote' => array('lastPrice' => 14.2, 'closePrice' => 14.0, 'totalVolume' => 0)),
	'errors' => array('invalidSymbols' => array('NOPE')),
);

$asked = array();
$source = schwab_source(array(schwab_json($quote_body)), $asked, $open + 3600);
$quotes = $source->quotes(array('SPY', '$VIX', 'NOPE'));
parse_str($asked[0]['request']->getUri()->getQuery(), $query);
check((string)$asked[0]['request']->getUri()->withQuery('') === 'https://api.schwabapi.com/marketdata/v1/quotes' && ($query['symbols'] ?? '') === 'SPY,$VIX,NOPE', 'All the symbols go in one request', json_encode($query));
check(array_keys($quotes) === array('SPY', '$VIX'), 'A symbol Schwab does not know is left out', json_encode(array_keys($quotes)));
$q = $quotes['SPY'] ?? array();
check(($q['last'] ?? 0) === 601.5 && ($q['prev_close'] ?? 0) === 595.0 && ($q['change'] ?? 0) === 6.5 && abs(($q['change_pct'] ?? 0) - 1.0924) < 0.001, 'In the regular session the price is the latest trade, and the change is from the previous close', json_encode($q));
check(array_key_exists('ext_last', $q) && $q['ext_last'] === null && $q['ext_change_pct'] === null, 'with no extended-hours price');
check(($q['day_volume'] ?? 0) === 41000000 && ($q['time'] ?? 0) === $open + 3590 && ($q['name'] ?? '') === 'SPDR S&P 500 ETF' && ($q['kind'] ?? '') === 'equity', 'Volume, time in seconds, name and kind come across', json_encode($q));
check(($quotes['$VIX']['kind'] ?? '') === 'index' && ($quotes['$VIX']['name'] ?? '') === '$VIX' && abs(($quotes['$VIX']['change'] ?? 0) - 0.2) < 1e-9, 'A quote with no name or regular block still comes across', json_encode($quotes['$VIX'] ?? null));

$asked = array();
$evening = $open + 9 * 3600; // 18:30
$source = schwab_source(array(schwab_json($quote_body)), $asked, $evening);
$late = $source->quotes(array('SPY'))['SPY'] ?? array();
check(($late['last'] ?? 0) === 600.0 && ($late['change'] ?? 0) === 5.0, 'After the close the main price is the regular session\'s close', json_encode($late));
check(($late['ext_last'] ?? 0) === 601.5 && abs(($late['ext_change_pct'] ?? 0) - 0.25) < 0.001, 'and the latest trade is the extended-hours price, with its move since the close', json_encode($late));

// Recorded from Schwab on a Saturday: closePrice has moved to Friday's own
// close, and a future asked for by its root comes back under its contract.
$rolled_body = array(
	'SPY' => array('assetMainType' => 'EQUITY', 'symbol' => 'SPY',
		'quote' => array('lastPrice' => 723.2894, 'closePrice' => 728.08, 'netChange' => -4.7906, 'totalVolume' => 54081271),
		'regular' => array('regularMarketLastPrice' => 728.08, 'regularMarketNetChange' => -11.1, 'regularMarketPercentChange' => -1.50166401)),
	'/ESZ26' => array('assetMainType' => 'FUTURE', 'symbol' => '/ESZ26',
		'quote' => array('lastPrice' => 7300.25, 'closePrice' => 7415.5, 'netChange' => -115.25),
		'reference' => array('description' => 'E-mini S&P 500 Index Futures,Dec-2026,ETH', 'product' => '/ES')),
);
$asked = array();
$source = schwab_source(array(schwab_json($rolled_body)), $asked, $evening);
$rolled = $source->quotes(array('SPY', '/ES'));
$q = $rolled['SPY'] ?? array();
check(($q['last'] ?? 0) === 728.08 && ($q['prev_close'] ?? 0) === 739.18 && abs(($q['change'] ?? 0) + 11.1) < 1e-9 && abs(($q['change_pct'] ?? 0) + 1.5017) < 0.001, 'Once Schwab has moved its close to the day\'s own, the day\'s change still shows', json_encode($q));
$es = $rolled['/ES'] ?? array();
check(($es['last'] ?? 0) === 7300.25 && abs(($es['change'] ?? 0) + 115.25) < 1e-9 && ($es['kind'] ?? '') === 'future', 'A future asked for by its root is found under its contract', json_encode($rolled));

// Recorded the same Saturday: an index's quote after the close has close = last
// and no regular block, so the previous close comes from the daily bars.
$vix_quote = array('$VIX' => array('assetMainType' => 'INDEX', 'symbol' => '$VIX',
	'quote' => array('lastPrice' => 21.67, 'closePrice' => 21.67, 'netChange' => 0, 'tradeTime' => ($open + 6 * 3600 + 2700) * 1000)));
$daily = function (int $y, int $m, int $d, float $close) {
	return array('open' => $close, 'high' => $close, 'low' => $close, 'close' => $close, 'volume' => 0, 'datetime' => gmmktime(6, 0, 0, $m, $d, $y) * 1000);
};
foreach (array(
	'with the trade\'s own day in the bars' => array($daily(2026, 12, 1, 19.5), $daily(2026, 12, 2, 20.0), $daily(2026, 12, 3, 21.67)),
	'and before that day has a bar'         => array($daily(2026, 12, 1, 19.5), $daily(2026, 12, 2, 20.0)),
) as $label => $candles) {
	$asked = array();
	$source = schwab_source(array(schwab_json($vix_quote), schwab_json(array('symbol' => '$VIX', 'candles' => $candles))), $asked, $evening);
	$vix = $source->quotes(array('$VIX'))['$VIX'] ?? array();
	parse_str(isset($asked[1]) ? $asked[1]['request']->getUri()->getQuery() : '', $query);
	check(($vix['prev_close'] ?? 0) === 20.0 && abs(($vix['change'] ?? 0) - 1.67) < 1e-9 && ($query['frequencyType'] ?? '') === 'daily',
		'After the close an index\'s change is from the day before, read from its daily bars, ' . $label, json_encode($vix));
}
$asked = array();
$source = schwab_source(array(schwab_json($vix_quote), schwab_json(array(), 500)), $asked, $evening);
$vix = $source->quotes(array('$VIX'))['$VIX'] ?? array();
check(($vix['last'] ?? 0) === 21.67 && ($vix['change'] ?? null) === 0.0, 'When the daily bars cannot be had, the quote still comes, with the change Schwab gave', json_encode($vix));
$asked = array();
$source = schwab_source(array(schwab_json($quote_body)), $asked, $open + 3600);
$source->quotes(array('$VIX'));
check(count($asked) === 1, 'In the regular session an index\'s quote asks nothing more');

$asked = array();
$source = schwab_source(array(), $asked);
check($source->quotes(array()) === array() && count($asked) === 0, 'No symbols asks nothing');

// =====================================================================
section('When Schwab says no');

$fails = array(
	array(401, 'reconnect', 'A token Schwab does not accept means sign in again'),
	array(429, 'slow_down', 'Too many requests means slow down'),
	array(404, 'no_history', 'A symbol Schwab does not chart has no history'),
	array(400, 'no_history', 'A request Schwab cannot read for a symbol has no history'),
	array(503, 'unavailable', 'A server error means unavailable'),
);
foreach ($fails as $fail) {
	$asked = array();
	$source = schwab_source(array(new Response($fail[0], array(), '{"errors":[]}')), $asked);
	$reason = schwab_reason(function () use ($source, $open) { $source->bars('SPY', '1m', $open, $open + 60, true); });
	check($reason === $fail[1], $fail[2], $reason);
}
$asked = array();
$source = schwab_source(array(new ConnectException('no route', new Request('GET', 'https://api.schwabapi.com'))), $asked);
check(schwab_reason(function () use ($source) { $source->quotes(array('SPY')); }) === 'unavailable', 'No connection means unavailable');
$asked = array();
$source = schwab_source(array(new Response(200, array(), '<html>maintenance</html>')), $asked);
check(schwab_reason(function () use ($source) { $source->quotes(array('SPY')); }) === 'unavailable', 'An answer that is not JSON means unavailable');
$asked = array();
$source = schwab_source(array(), $asked);
check(schwab_reason(function () use ($source, $open) { $source->bars('SPY', '2h', $open, $open + 60, true); }) === 'unavailable' && count($asked) === 0, 'An interval Schwab has no name for is refused without asking');

harness_finish();
