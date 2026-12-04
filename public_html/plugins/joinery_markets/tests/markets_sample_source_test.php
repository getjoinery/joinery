<?php
/** @joinery-test
 * name: markets_sample_source
 * tier: safe
 * parallel: true
 * env: any
 * covers: [plugins/joinery_markets/includes/sources/*.php, plugins/joinery_markets/includes/MarketSessions.php]
 */
/**
 * PURPOSE: Pins the demo price source, which is what every member sees until
 * a real source is connected and what the page is built and tested against.
 *
 * It has to behave like a market feed for the chart to be trusted on a real
 * one: the same question always gets the same answer, bars open only when the
 * exchange is open, a bar's high and low contain its open and close, and a
 * quote agrees with the bars.
 *
 * Run:  php plugins/joinery_markets/tests/markets_sample_source_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

// Thursday 3 Dec 2026, 11:17:20 New York: mid regular session.
$now = gmmktime(16, 17, 20, 12, 3, 2026);
$source = new SampleMarketSource($now);
$day = MarketSessions::dayStart($now);

$shape_ok = function (array $bars): string {
	$prev = 0;
	foreach ($bars as $b) {
		if (count($b) !== 6) return 'a bar without six fields';
		if ($b[0] <= $prev) return 'bars out of order at ' . $b[0];
		if ($b[2] < max($b[1], $b[4]) || $b[3] > min($b[1], $b[4])) return 'high/low do not contain open/close at ' . $b[0];
		if ($b[3] <= 0 || $b[5] < 0) return 'a price or volume below zero at ' . $b[0];
		$prev = $b[0];
	}
	return '';
};

// =====================================================================
section('Intraday bars');

$from = $day - 3 * 86400;
$ext = $source->bars('SPY', '1m', $from, $now, true);
$reg = $source->bars('SPY', '1m', $from, $now, false);
check(count($ext) > 1000, 'A few days of one-minute bars come back', (string)count($ext));
check($shape_ok($ext) === '', 'Bars are in time order, with highs and lows around the open and close', $shape_ok($ext));
check($ext === $source->bars('SPY', '1m', $from, $now, true), 'The same question gets the same bars');
check($ext !== $source->bars('QQQ', '1m', $from, $now, true), 'Another symbol gets other bars');

$outside = 0;
foreach ($ext as $b) {
	if (MarketSessions::sessionAt($b[0]) === 'closed') $outside++;
}
check($outside === 0, 'With extended hours, every bar opens between 04:00 and 20:00 on a trading day', "$outside outside");
$not_regular = 0;
foreach ($reg as $b) {
	if (MarketSessions::sessionAt($b[0]) !== 'regular') $not_regular++;
}
check($not_regular === 0 && count($reg) < count($ext), 'Without them, every bar opens between 09:30 and 16:00', "$not_regular outside, " . count($reg) . ' vs ' . count($ext));

$last = end($ext);
check($last[0] === $now - ($now % 60), 'The newest bar is the minute still forming', gmdate('H:i:s', $last[0]));
check($last[0] <= $now && $ext[0][0] >= $from, 'No bar is newer than now or older than asked for');

$five = $source->bars('SPY', '5m', $from, $now, true);
check($shape_ok($five) === '' && $five[0][0] % 300 === 0, 'Five-minute bars open on five-minute marks', $shape_ok($five));
$by_time = array();
foreach ($ext as $b) { $by_time[$b[0]] = $b; }
$b5 = $five[count($five) - 3];
$inside = array();
for ($t = $b5[0]; $t < $b5[0] + 300; $t += 60) { if (isset($by_time[$t])) $inside[] = $by_time[$t]; }
check(count($inside) === 5 && abs($b5[1] - $inside[0][1]) < 0.011 && abs($b5[4] - $inside[4][4]) < 0.011,
	'A five-minute bar opens where its first minute opens and closes where its last closes',
	json_encode(array($b5, $inside[0] ?? null, $inside[4] ?? null)));

$weekend = gmmktime(17, 0, 0, 12, 5, 2026);
$sat = (new SampleMarketSource($weekend))->bars('SPY', '1m', $weekend - 3600, $weekend, true);
check($sat === array(), 'An hour of a Saturday holds no bars', (string)count($sat));

// =====================================================================
section('Daily and weekly bars');

$daily = $source->bars('SPY', 'D', $now - 60 * 86400, $now, false);
check(count($daily) >= 38 && count($daily) <= 44, 'Sixty calendar days hold about forty-two daily bars', (string)count($daily));
check($shape_ok($daily) === '', 'Daily bars are well formed', $shape_ok($daily));
$bad = 0;
foreach ($daily as $b) {
	$d = MarketSessions::dayStart($b[0]);
	if (!MarketSessions::isTradingDay($d) || $b[0] !== $d + MarketSessions::OPEN) $bad++;
}
check($bad === 0, 'A daily bar is stamped 09:30 on a trading day', "$bad not");
check(end($daily)[0] === $day + MarketSessions::OPEN, 'Today has a daily bar once the regular session is open');

$weekly = $source->bars('SPY', 'W', $now - 60 * 86400, $now, false);
check(count($weekly) >= 8 && count($weekly) <= 10 && $shape_ok($weekly) === '', 'Sixty days hold about nine weekly bars', count($weekly) . ' ' . $shape_ok($weekly));
$w = $weekly[count($weekly) - 2];
$days_in = array_values(array_filter($daily, function ($b) use ($w) { return $b[0] >= $w[0] && $b[0] < $w[0] + 5 * 86400; }));
check(count($days_in) === 5 && $w[1] === $days_in[0][1] && $w[4] === $days_in[4][4]
	&& $w[2] === max(array_column($days_in, 2)) && $w[3] === min(array_column($days_in, 3)),
	'A weekly bar is its five days: first open, last close, highest high, lowest low', json_encode(array($w, count($days_in))));

// =====================================================================
section('Quotes');

$quotes = $source->quotes(array('SPY', 'QQQ'));
check(array_keys($quotes) === array('SPY', 'QQQ'), 'One quote per symbol asked for, keyed by symbol', json_encode(array_keys($quotes)));
$q = $quotes['SPY'];
$missing = array_diff(array('last', 'prev_close', 'change', 'change_pct', 'day_volume', 'time', 'name', 'kind'), array_keys($q));
check($missing === array(), 'A quote carries price, previous close, change, volume, time and name', implode(',', $missing));
check(abs($q['last'] - $last[4]) < 0.011, 'The quote\'s price is where the forming bar stands', $q['last'] . ' vs ' . $last[4]);
check(abs($q['change'] - ($q['last'] - $q['prev_close'])) < 0.011 && abs($q['change_pct'] - $q['change'] / $q['prev_close'] * 100) < 0.011,
	'Change and percent change follow from the price and the previous close', json_encode($q));
$yesterday = $daily[count($daily) - 2];
check(abs($q['prev_close'] - $yesterday[4]) < 0.011, 'The previous close is yesterday\'s daily close', $q['prev_close'] . ' vs ' . $yesterday[4]);
check(!isset($q['ext_last']) || $q['ext_last'] === null, 'In the regular session there is no extended-hours price', json_encode($q['ext_last'] ?? null));

$evening = gmmktime(23, 30, 0, 12, 3, 2026); // 18:30 New York
$late = (new SampleMarketSource($evening))->quotes(array('SPY'))['SPY'];
$late_daily = (new SampleMarketSource($evening))->bars('SPY', 'D', $evening - 5 * 86400, $evening, false);
check(isset($late['ext_last']) && is_numeric($late['ext_last']) && isset($late['ext_change_pct']), 'After the close a quote carries an extended-hours price', json_encode($late));
check(abs($late['last'] - end($late_daily)[4]) < 0.011, 'After the close the main price is the regular close', $late['last'] . ' vs ' . end($late_daily)[4]);

harness_finish();
