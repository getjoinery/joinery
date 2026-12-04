<?php
/** @joinery-test
 * name: markets_math
 * tier: safe
 * parallel: true
 * env: any
 * needs: [node]
 * covers: [plugins/joinery_markets/assets/js/markets-math.js, plugins/joinery_markets/assets/js/markets-indicators.js, plugins/joinery_markets/includes/MarketSessions.php]
 */
/**
 * PURPOSE: Pins the chart's arithmetic, by running the page's own
 * markets-math.js and markets-indicators.js under node.
 *
 * A wrong indicator does not crash; it draws a believable line in the wrong
 * place. So each one is checked against a second, deliberately naive working
 * of the same numbers, or against a published worked example:
 *
 *   - simple, exponential and Wilder averages
 *   - RSI against Wilder's own worked example (70.46 on day 14)
 *   - MACD, ADX on series whose answer is known by construction
 *   - VWAP and its deviation band against sums done longhand, and its restart
 *     at each anchor
 *   - the day-average level, with and without today
 *
 * and the exchange clock the time axis is built on:
 *
 *   - daylight-saving edges, and that the page's clock and the server's
 *     (MarketSessions) give the same answer for every hour of a year
 *   - which bar an instant belongs to, and stepping across nights, weekends
 *   - 30-minute bars rolled up into hours, each session cut from its own start
 *
 * Run:  php plugins/joinery_markets/tests/markets_math_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$js_dir = PathHelper::getIncludePath('plugins/joinery_markets/assets/js');

// One instant per 7 hours across 2026, so every weekday, hour and both
// daylight-saving edges are sampled. The server's answers go to the driver,
// which reports any the page's clock disagrees with.
$samples = array();
for ($t = gmmktime(0, 0, 0, 1, 1, 2026); $t < gmmktime(0, 0, 0, 1, 1, 2027); $t += 7 * 3600 + 60) {
	$samples[] = array($t, MarketSessions::offset($t), MarketSessions::dayStart($t), MarketSessions::sessionAt($t));
}

$driver = <<<'JS'
const path = require('path');
const fs = require('fs');
const dir = process.argv[2];
const M = require(path.join(dir, 'markets-math.js'));
const I = require(path.join(dir, 'markets-indicators.js'));
const samples = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const out = {};
const near = (a, b, eps) => Math.abs(a - b) <= (eps || 1e-9);
const utc = (y, mo, d, h, mi) => Date.UTC(y, mo - 1, d, h, mi || 0) / 1000;

// A repeatable pseudo-random walk.
let seed = 12345;
const rnd = () => { seed = (seed * 1103515245 + 12345) % 2147483648; return seed / 2147483648; };
const values = []; let v = 100;
for (let i = 0; i < 300; i++) { v += (rnd() - 0.5) * 2; values.push(v); }

// ---- averages ----
const naiveSma = (xs, n, i) => xs.slice(i - n + 1, i + 1).reduce((a, b) => a + b, 0) / n;
const sma = M.sma(values, 20);
out.sma_blank = sma.slice(0, 19).every(isNaN);
out.sma_match = [19, 20, 150, 299].every(i => near(sma[i], naiveSma(values, 20, i), 1e-9));
const ema = M.ema(values, 10);
let e = naiveSma(values, 10, 9); let emaOk = near(ema[9], e);
for (let i = 10; i < 300; i++) { e = values[i] * (2 / 11) + e * (9 / 11); emaOk = emaOk && near(ema[i], e, 1e-9); }
out.ema_match = emaOk;
const rma = M.rma(values, 14);
let r = naiveSma(values, 14, 13); let rmaOk = near(rma[13], r);
for (let i = 14; i < 300; i++) { r = (r * 13 + values[i]) / 14; rmaOk = rmaOk && near(rma[i], r, 1e-9); }
out.rma_match = rmaOk;
out.sma_skips_leading_blanks = near(M.sma([NaN, NaN, 1, 2, 3], 3)[4], 2) && isNaN(M.sma([NaN, NaN, 1, 2, 3], 3)[3]);

// ---- RSI: Wilder's worked example ----
const wilder = [44.34, 44.09, 44.15, 43.61, 44.33, 44.83, 45.10, 45.42, 45.84, 46.08, 45.89, 46.03, 45.61, 46.28, 46.28, 46.00, 46.03, 46.41, 46.22, 45.64, 46.21];
const rsi = M.rsi(wilder, 14);
out.rsi = [rsi[14], rsi[15], rsi[16]].map(x => Math.round(x * 100) / 100);
out.rsi_blank = rsi.slice(0, 14).every(isNaN);
out.rsi_all_up = M.rsi([1, 2, 3, 4, 5, 6], 3)[5];
out.rsi_all_down = M.rsi([6, 5, 4, 3, 2, 1], 3)[5];

// ---- MACD ----
const flat = M.macd(new Array(80).fill(50), 12, 26, 9);
out.macd_flat = near(flat.macd[79], 0) && near(flat.signal[79], 0) && near(flat.hist[79], 0);
const macd = M.macd(values, 12, 26, 9);
const fast = M.ema(values, 12), slow = M.ema(values, 26);
out.macd_is_fast_minus_slow = [25, 100, 299].every(i => near(macd.macd[i], fast[i] - slow[i]));
out.macd_first_values = [isNaN(macd.macd[24]), !isNaN(macd.macd[25]), isNaN(macd.signal[32]), !isNaN(macd.signal[33])];
out.macd_hist = near(macd.hist[200], macd.macd[200] - macd.signal[200]);

// ---- ADX ----
const rising = []; for (let i = 0; i < 80; i++) { rising.push([i * 60, 100 + i, 101.5 + i, 99.5 + i, 101 + i, 1000]); }
const up = M.adx(rising, 14, 14);
out.adx_rising = { plus: up.plusDI[79] > 40, minus: near(up.minusDI[79], 0), adx: near(up.adx[79], 100, 1e-6) };
const falling = rising.map((b, i) => [b[0], 300 - i, 301.5 - i, 299.5 - i, 299 - i, 1000]);
const down = M.adx(falling, 14, 14);
out.adx_falling = { plus: near(down.plusDI[79], 0), minus: down.minusDI[79] > 40, adx: near(down.adx[79], 100, 1e-6) };
out.adx_first = [isNaN(up.plusDI[13]), !isNaN(up.plusDI[14]), isNaN(up.adx[26]), !isNaN(up.adx[27])];

// ---- VWAP ----
// Two trading days of 1-minute bars, extended hours: Thu 3 and Fri 4 Dec 2026.
const day1 = M.dayStart(utc(2026, 12, 3, 15)), day2 = M.dayStart(utc(2026, 12, 4, 15));
const bars = [];
[day1, day2].forEach(day => {
	M.slotOffsets('1m', true).forEach(s => {
		const o = 100 + rnd() * 5, c = 100 + rnd() * 5;
		bars.push([day + s, o, Math.max(o, c) + rnd(), Math.min(o, c) - rnd(), c, Math.floor(rnd() * 900) + 100]);
	});
});
const perDay = M.slotOffsets('1m', true).length;
out.slots_per_extended_day = perDay;
const longhand = (from, to) => {
	let sv = 0, spv = 0, sppv = 0;
	for (let i = from; i <= to; i++) { const p = (bars[i][2] + bars[i][3] + bars[i][4]) / 3; sv += bars[i][5]; spv += p * bars[i][5]; sppv += p * p * bars[i][5]; }
	const w = spv / sv; return [w, Math.sqrt(Math.max(sppv / sv - w * w, 0))];
};
const vw = M.vwap(bars, 'day', 'hlc3');
const a = longhand(0, 500), b = longhand(perDay, perDay + 300);
out.vwap_day = near(vw.vwap[500], a[0], 1e-9) && near(vw.stdev[500], a[1], 1e-7);
out.vwap_restarts = near(vw.vwap[perDay + 300], b[0], 1e-9) && near(vw.stdev[perDay + 300], b[1], 1e-7);
const firstP = (bars[perDay][2] + bars[perDay][3] + bars[perDay][4]) / 3;
out.vwap_first_bar_of_day = near(vw.vwap[perDay], firstP) && near(vw.stdev[perDay], 0, 1e-6);
const reg = M.vwap(bars, 'regular', 'hlc3');
const openIdx = M.slotOffsets('1m', true).indexOf(M.OPEN);
const c2 = longhand(openIdx, openIdx + 60);
out.vwap_regular = [isNaN(reg.vwap[openIdx - 1]), near(reg.vwap[openIdx + 60], c2[0], 1e-9), isNaN(reg.vwap[perDay + openIdx - 1])];
const wk = M.vwap(bars, 'week', 'hlc3');
const d = longhand(0, perDay + 300);
out.vwap_week_spans_days = near(wk.vwap[perDay + 300], d[0], 1e-9);
const vwapDef = I.defs.vwap;
const vout = vwapDef.compute({ bars: bars }, I.resolveParams('vwap', { band1: 2 }));
out.vwap_band = near(vout.bands[0].upper[500], a[0] + 2 * a[1], 1e-7) && near(vout.bands[0].lower[500], a[0] - 2 * a[1], 1e-7) && vout.bands.length === 1;
out.vwap_breaks = vout.breaks;

// ---- day average ----
const daily = []; let dd = M.dayStart(utc(2026, 11, 2, 15));
for (let i = 0; i < 30; i++) { daily.push([dd + M.OPEN, 0, 0, 0, 10 + i, 0]); dd = M.nextTradingDay(dd); }
const today = M.dayStart(daily[29][0]);
// Today's own daily bar is in the list: it must not be counted twice.
out.dayavg_with_today = M.dayAverage(daily, 5, true, 100, today);      // closes 35,36,37,38 + 100
out.dayavg_without_today = M.dayAverage(daily, 5, false, 100, today);  // closes 34..38
out.dayavg_too_few = isNaN(M.dayAverage(daily, 200, true, 100, today));
const level = I.defs.dayavg.compute({ daily: daily, lastPrice: 100, today: today }, I.resolveParams('dayavg', { days: 5 }));
out.dayavg_away = Math.round(level.away * 100) / 100;

// ---- the clock ----
out.clock_disagreements = samples.filter(s => M.offset(s[0]) !== s[1] || M.dayStart(s[0]) !== s[2] || M.session(s[0]) !== s[3]).length;
out.clock_samples = samples.length;
out.dst = [M.offset(utc(2026, 3, 8, 6, 59)), M.offset(utc(2026, 3, 8, 7)), M.offset(utc(2026, 11, 1, 5, 59)), M.offset(utc(2026, 11, 1, 6))];
out.sessions = [utc(2026, 12, 3, 8, 59), utc(2026, 12, 3, 9), utc(2026, 12, 3, 14, 30), utc(2026, 12, 3, 21), utc(2026, 12, 4, 1), utc(2026, 12, 5, 15)].map(M.session);
const iso = t => t === null ? null : new Date(t * 1000).toISOString().slice(0, 16);
out.slot_1h_regular = iso(M.slotContaining(utc(2026, 12, 3, 15, 31), '1h', true));
out.slot_1h_pre = iso(M.slotContaining(utc(2026, 12, 3, 14, 29), '1h', true));
out.slot_4h_post = iso(M.slotContaining(utc(2026, 12, 3, 22, 10), '4h', true));
out.slot_closed = M.slotContaining(utc(2026, 12, 5, 15), '1m', true);
out.slot_regular_only = M.slotContaining(utc(2026, 12, 3, 13), '5m', false);
out.slot_end = [iso(M.slotEnd(utc(2026, 12, 3, 20, 30), '1h')), iso(M.slotEnd(utc(2026, 12, 3, 14), '1h')), iso(M.slotEnd(utc(2026, 12, 3, 14, 30), 'D'))];

// Stepping: Friday's last regular 5-minute bar, one step on, is Monday's first.
const friLast = utc(2026, 12, 4, 20, 55);
out.step_over_weekend = iso(M.slotStep(friLast, 1, '5m', false));
out.step_back_over_weekend = iso(M.slotStep(utc(2026, 12, 7, 14, 30), -1, '5m', false));
out.step_extended_overnight = iso(M.slotStep(utc(2026, 12, 3, 0, 59) + 86400, 1, '1m', true));
out.step_day = iso(M.slotStep(utc(2026, 12, 4, 14, 30), 1, 'D', true));
let roundTrips = 0, tried = 0;
[['1m', true], ['5m', false], ['30m', true], ['1h', true], ['4h', true], ['D', true]].forEach(pair => {
	const start = pair[0] === 'D' ? day1 + M.OPEN : M.slotContaining(utc(2026, 12, 3, 15, 31), pair[0], pair[1]);
	[-4000, -391, -1, 1, 7, 960, 4000].forEach(n => {
		tried++;
		const there = M.slotStep(start, n, pair[0], pair[1]);
		if (M.slotsBetween(start, there, pair[0], pair[1]) === n && M.slotStep(there, -n, pair[0], pair[1]) === start) { roundTrips++; }
	});
});
out.round_trips = [roundTrips, tried];
// Across the March daylight-saving change the slots keep their wall-clock times.
out.step_over_dst = iso(M.slotStep(utc(2026, 3, 6, 20, 30), 1, '30m', false));

// ---- rolling up ----
const half = [];
M.slotOffsets('30m', true).forEach((s, i) => half.push([day1 + s, i, i + 2, i - 2, i + 1, 10]));
const hours = M.rollUp(half, '1h');
out.rollup_1h_count = hours.length;
out.rollup_1h_starts = hours.slice(5, 8).map(h => iso(h[0]));
const h930 = hours.find(h => h[0] === day1 + M.OPEN);
const i930 = M.slotOffsets('30m', true).indexOf(M.OPEN);
out.rollup_bar = [h930[1] === i930, h930[2] === i930 + 3, h930[3] === i930 - 2, h930[4] === i930 + 2, h930[5] === 20];
// 04:00-09:30 is five and a half hours: the last pre-market hour holds one half-hour bar.
out.rollup_short_bar = hours.find(h => h[0] === day1 + 9 * 3600)[5];
out.rollup_4h_starts = M.rollUp(half, '4h').map(h => iso(h[0]));
out.merge = M.mergeBars([[1, 1], [2, 2], [3, 3]], [[3, 30], [4, 40]]).map(b => b[1]);
out.index_at = [M.indexAtOrBefore(half, half[5][0] + 10), M.indexAtOrBefore(half, half[0][0] - 1)];
out.line_at = [M.lineAt(10, 100, 20, 110, 30), M.lineAt(10, 100, 20, 110, 0), M.lineAt(5, 7, 5, 9, 99)];

// ---- the indicator list ----
const layout = I.defaultLayout();
out.default_types = layout.indicators.map(i => i.type + (i.params.length || i.params.days ? ':' + (i.params.length || i.params.days) : ''));
const clean = I.normalizeLayout({ symbol: 'XYZ', interval: '9m', panes: [], indicators: [
	{ id: 'a', type: 'ma', params: [] }, { id: 'a', type: 'ma' }, { id: 'b', type: 'nonsense' },
	{ id: 'c', type: 'rsi' }, { id: 'd', type: 'rsi' }, { id: 'e', type: 'ma', hidden: 1 } ] });
out.normalized = [clean.symbol, clean.interval, Array.isArray(clean.panes), clean.indicators.map(i => i.id).join(','), Array.isArray(clean.indicators[0].params), clean.indicators[2].hidden];
const p = I.resolveParams('ma', { length: '99999', kind: 'bogus', color: 'red;', source: 'hlc3' });
out.resolved = [p.length, p.kind, p.color, p.source];
out.adx_bands = [5, 20, 25, 49.9, 50].map(x => I.defs.adx.band(I.resolveParams('adx', {}), x).name);
// Every indicator computes and plots over real-shaped bars without throwing.
out.all_compute = Object.keys(I.defs).map(type => {
	const params = I.resolveParams(type, {});
	const res = I.defs[type].compute({ bars: bars, daily: daily, lastPrice: 100, today: today }, params);
	return type + ':' + I.defs[type].plots(params, res).length + ':' + I.defs[type].values(params, res, bars.length - 1).length;
});

process.stdout.write(JSON.stringify(out));
JS;

$dir = harness_scratch_dir('markets_math');
file_put_contents("$dir/driver.js", $driver);
file_put_contents("$dir/samples.json", json_encode($samples));
$raw = (string)shell_exec('node ' . escapeshellarg("$dir/driver.js") . ' ' . escapeshellarg($js_dir) . ' ' . escapeshellarg("$dir/samples.json") . ' 2>&1');
$r = json_decode($raw, true);

section('The page scripts run under node');
check(is_array($r), 'markets-math.js and markets-indicators.js load and the driver finishes', substr($raw, 0, 2000));
$r = is_array($r) ? $r : array();
$is = function (string $key, $want, string $label) use ($r) {
	$got = $r[$key] ?? null;
	check($got === $want, $label, $key . ' = ' . json_encode($got) . ', wanted ' . json_encode($want));
};

section('Averages');
$is('sma_blank', true, 'A simple average has no value until it has enough bars');
$is('sma_match', true, 'A simple average matches the sum done longhand');
$is('ema_match', true, 'An exponential average starts from the simple average and weights by 2/(n+1)');
$is('rma_match', true, 'Wilder smoothing weights by 1/n');
$is('sma_skips_leading_blanks', true, 'An average of a series that starts blank counts from its first value');

section('RSI');
$is('rsi', array(70.46, 66.25, 66.48), 'RSI 14 matches Wilder\'s worked example');
$is('rsi_blank', true, 'RSI has no value for its first n bars');
check(($r['rsi_all_up'] ?? null) == 100 && ($r['rsi_all_down'] ?? null) == 0, 'RSI is 100 on a rise with no falls and 0 on the reverse', json_encode(array($r['rsi_all_up'] ?? null, $r['rsi_all_down'] ?? null)));

section('MACD');
$is('macd_flat', true, 'MACD of a flat price is zero throughout');
$is('macd_is_fast_minus_slow', true, 'The MACD line is the fast average minus the slow one');
$is('macd_first_values', array(true, true, true, true), 'The line starts at bar 26 and the signal 8 bars later');
$is('macd_hist', true, 'The histogram is the line minus the signal');

section('ADX');
$is('adx_rising', array('plus' => true, 'minus' => true, 'adx' => true), 'A steady rise: +DI leads, -DI is zero, ADX reaches 100');
$is('adx_falling', array('plus' => true, 'minus' => true, 'adx' => true), 'A steady fall: -DI leads, +DI is zero, ADX reaches 100');
$is('adx_first', array(true, true, true, true), 'The direction lines start at bar 15 and ADX 13 bars later');
$is('adx_bands', array('Weak', 'Building', 'Strong', 'Strong', 'Very strong'), 'ADX is named weak, building, strong, very strong at 20, 25 and 50');

section('VWAP');
$is('slots_per_extended_day', 960, 'An extended day holds 960 one-minute bars');
$is('vwap_day', true, 'VWAP and its deviation match the sums done longhand');
$is('vwap_restarts', true, 'VWAP starts over on the next trading day');
$is('vwap_first_bar_of_day', true, 'The first bar of a day is its own VWAP, with no deviation');
$is('vwap_regular', array(true, true, true), 'Anchored at the regular open, VWAP has no value before 09:30');
$is('vwap_week_spans_days', true, 'Anchored weekly, VWAP carries across days');
$is('vwap_band', true, 'The band is VWAP plus and minus its multiple of the deviation, and only bands above zero exist');
$is('vwap_breaks', array(960), 'The line is broken where the anchor restarts');

section('Day average level');
check(abs(($r['dayavg_with_today'] ?? 0) - (35 + 36 + 37 + 38 + 100) / 5) < 1e-9, 'With today counted, the newest price stands in for today and today\'s own daily bar is not counted twice', json_encode($r['dayavg_with_today'] ?? null));
check(abs(($r['dayavg_without_today'] ?? 0) - 36) < 1e-9, 'Without today, the level is the last n finished days', json_encode($r['dayavg_without_today'] ?? null));
$is('dayavg_too_few', true, 'Too few days gives no level');
check(abs(($r['dayavg_away'] ?? 0) - 103.25) < 0.01, 'The label is how far the price is from the level, in percent', json_encode($r['dayavg_away'] ?? null));

section('The exchange clock');
check(($r['clock_samples'] ?? 0) > 1000 && ($r['clock_disagreements'] ?? -1) === 0, 'Page and server agree on offset, trading day and session for every sampled hour of 2026', json_encode(array($r['clock_samples'] ?? null, $r['clock_disagreements'] ?? null)));
$is('dst', array(-18000, -14400, -14400, -18000), 'Daylight saving starts the second Sunday of March and ends the first Sunday of November');
$is('sessions', array('closed', 'pre', 'regular', 'post', 'closed', 'closed'), '04:00 pre-market, 09:30 regular, 16:00 after hours, 20:00 closed, weekends closed');
$is('slot_1h_regular', '2026-12-03T15:30', 'Hourly bars in the regular session open on the half hour');
$is('slot_1h_pre', '2026-12-03T14:00', 'Hourly bars before the open run from 04:00');
$is('slot_4h_post', '2026-12-03T21:00', 'After-hours bars run from 16:00');
$is('slot_closed', null, 'No bar on a weekend');
$is('slot_regular_only', null, 'With extended hours off, no bar before 09:30');
$is('slot_end', array('2026-12-03T21:00', '2026-12-03T14:30', '2026-12-03T21:00'), 'A bar ends at its length or its session\'s end, whichever is first');
$is('step_over_weekend', '2026-12-07T14:30', 'One bar after Friday\'s last is Monday\'s first');
$is('step_back_over_weekend', '2026-12-04T20:55', 'One bar before Monday\'s first is Friday\'s last');
$is('step_extended_overnight', '2026-12-04T09:00', 'One bar after 19:59 is 04:00 the next trading day');
$is('step_day', '2026-12-07T14:30', 'One daily bar after Friday is Monday');
check(($r['round_trips'] ?? array(0, 1)) === array(42, 42), 'Stepping n bars and counting the bars between agree, forwards and back', json_encode($r['round_trips'] ?? null));
$is('step_over_dst', '2026-03-09T13:30', 'Across the daylight-saving change the open stays at 09:30');

section('Rolling half-hour bars up');
$is('rollup_1h_count', 17, 'An extended day is 17 hourly bars: 6 before the open, 7 regular, 4 after');
$is('rollup_1h_starts', array('2026-12-03T14:00', '2026-12-03T14:30', '2026-12-03T15:30'), 'The regular session restarts the hourly count at 09:30');
$is('rollup_bar', array(true, true, true, true, true), 'A rolled-up bar takes the first open, last close, highest high, lowest low and the volume of both');
$is('rollup_short_bar', 10, 'The last pre-market hour holds a single half-hour bar');
$is('rollup_4h_starts', array('2026-12-03T09:00', '2026-12-03T13:00', '2026-12-03T14:30', '2026-12-03T18:30', '2026-12-03T21:00'), 'Four-hour bars are cut the same way');
$is('merge', array(1, 2, 30, 40), 'Fresh bars replace the ones they overlap and extend the list');
$is('index_at', array(5, -1), 'A time finds the bar that contains it');
check(($r['line_at'] ?? null) == array(120, 90, 7), 'A line is read by bar count beyond both anchors', json_encode($r['line_at'] ?? null));

section('The indicator list');
$is('default_types', array('ma:50', 'vwap', 'dayavg:5', 'dayavg:200', 'volume', 'adx', 'macd', 'rsi'), 'A new member starts with the owner\'s set');
$is('normalized', array('XYZ', '1m', false, 'a,c,e', false, true), 'A saved layout loses unknown indicators, repeats and bad intervals, and stored empty lists become empty settings');
$is('resolved', array(2000, 'sma', '#f08c00', 'hlc3'), 'Settings are held to their limits and choices');
check(count($r['all_compute'] ?? array()) === 7, 'All seven indicators compute, plot and report values', json_encode($r['all_compute'] ?? null));

harness_finish();
