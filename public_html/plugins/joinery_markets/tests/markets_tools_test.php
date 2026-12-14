<?php
/** @joinery-test
 * name: markets_tools
 * tier: safe
 * parallel: true
 * env: any
 * needs: [node]
 * covers: [plugins/joinery_markets/assets/js/markets-tools.js, plugins/joinery_markets/data/market_drawings_class.php]
 */
/**
 * PURPOSE: Pins where the drawing tools put their lines, by running the
 * page's own markets-tools.js under node on a chart whose screen mapping is
 * known (bar i at x = 100 + 10i, price p at y = 500 - 10p).
 *
 * A wrong drawing tool does not crash; it draws a believable level in the
 * wrong place. So each tool's defining arithmetic is checked against the
 * rule it is meant to follow:
 *
 *   - every tool builds from its anchors and draws only finite coordinates,
 *     and the server's list of kinds and anchor counts matches the page's
 *   - Fib retracement: level 0 on the second click, 1 on the first, reverse
 *   - trend-based extension, Fib channel, Fib time zone, trend-based Fib time
 *   - pitchfork origins (Andrews, Schiff, modified Schiff) and the median line
 *   - the regression channel against a least-squares fit done longhand
 *   - the disjoint channel's mirrored second line, the Gann fan's ratios, the
 *     fixed Gann square holding its price per bar, the info line's numbers
 *   - long and short positions: where a trade closes, its quantity, its
 *     starting box; the forecast's verdict; the copied bars pattern
 *   - anchored VWAP and the volume profile (point of control, value area)
 *   - the harmonic patterns' ratios, the triangle's apex, the neckline,
 *     Elliott wave labels by degree, cyclic lines and the sine line
 *   - the rectangle's handles, the rotated rectangle, ellipse and arc from
 *     their third click, the curve's handle, the arrow marks, the polyline,
 *     the ghost feed's candles
 *
 * Run:  php plugins/joinery_markets/tests/markets_tools_test.php
 *
 * @version 1.4
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$js_dir = PathHelper::getIncludePath('plugins/joinery_markets/assets/js');

$driver = <<<'JS'
const path = require('path');
const fs = require('fs');
const T = require(path.join(process.argv[2], 'markets-tools.js'));
const kinds = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const out = {};
const near = (a, b, eps) => Math.abs(a - b) <= (eps || 1e-6);

// A random walk for the bars: [t, o, h, l, c, v].
let seed = 7;
const rnd = () => { seed = (seed * 1103515245 + 12345) % 2147483648; return seed / 2147483648; };
const bars = []; let v = 100;
for (let i = 0; i < 200; i++) { const o = v; v += (rnd() - 0.5) * 2; bars.push([60 * (i + 1), o, Math.max(o, v) + 0.3, Math.min(o, v) - 0.3, v, 1000]); }

const g = {
	x: i => 100 + 10 * i, y: p => 500 - 10 * p, w: 1000, h: 600, bars, barW: 10,
	fmt: p => p.toFixed(2), span: (a, b) => Math.abs(b - a) + 's'
};
const A = (i, p) => ({ i, p, t: 60 * (i + 1), x: g.x(i), y: g.y(p) });
const style = (key, extra) => Object.assign(JSON.parse(JSON.stringify(T.TOOLS[key].defaults)), extra || {});
const build = (key, P, extra) => T.TOOLS[key].build(P, style(key, extra), g);
const lines = res => res.prims.filter(p => p.k === 'line');
const flatAt = (res, price) => lines(res).some(l => near(l.a[1], g.y(price)) && near(l.b[1], g.y(price)));
const uprightAt = (res, i) => lines(res).some(l => near(l.a[0], g.x(i)) && near(l.b[0], g.x(i)));
const through = (l, pt) => Math.abs((l.b[0] - l.a[0]) * (pt[1] - l.a[1]) - (l.b[1] - l.a[1]) * (pt[0] - l.a[0])) / Math.hypot(l.b[0] - l.a[0], l.b[1] - l.a[1]) < 1e-6;

// ---- every tool ----
const sample = [A(10, 100), A(30, 112), A(45, 94), A(55, 108), A(62, 97), A(70, 111), A(80, 99)];
const bad = [];
T.ORDER.forEach(key => {
	const tool = T.TOOLS[key];
	try {
		const res = tool.build(sample.slice(0, tool.anchors || sample.length), style(key, { text: 'x' }), g);
		const nums = [];
		res.prims.forEach(p => ['a', 'b'].forEach(k => p[k] && nums.push(...p[k])));
		res.prims.forEach(p => p.pts && p.pts.forEach(q => nums.push(...q)));
		res.prims.forEach(p => ['x', 'y', 'cx', 'cy', 'rx', 'ry'].forEach(k => p[k] !== undefined && nums.push(p[k])));
		if (!res.prims.length || nums.some(n => !Number.isFinite(n))) { bad.push(key); }
	} catch (e) { bad.push(key + ': ' + e.message); }
});
out.all_build = bad;
const pageKinds = {};
T.ORDER.forEach(key => { pageKinds[T.TOOLS[key].kind] = T.TOOLS[key].anchors; });
out.kinds_match = JSON.stringify(Object.keys(pageKinds).sort().map(k => [k, pageKinds[k]])) === JSON.stringify(Object.keys(kinds).sort().map(k => [k, kinds[k]]));

// ---- Fibonacci ----
const fib = build('fib', [A(0, 100), A(10, 110)]);
out.fib = [flatAt(fib, 110), flatAt(fib, 100), flatAt(fib, 110 - 10 * 0.618), flatAt(fib, 110 + 10 * 0.618)];
const fibR = build('fib', [A(0, 100), A(10, 110)], { reverse: true });
out.fib_reverse = [flatAt(fibR, 100), flatAt(fibR, 100 + 10 * 0.618)];
const fibAll = build('fib', [A(0, 100), A(10, 110)], { levels: [{ v: 0.5, on: true, c: '#000000' }, { v: 0.25, on: false, c: '#000000' }] });
out.fib_only_shown = [flatAt(fibAll, 105), flatAt(fibAll, 107.5), lines(fibAll).filter(l => !l.nohit).length];
const ext = build('fibext', [A(0, 100), A(10, 110), A(15, 105)]);
out.fibext = [flatAt(ext, 105), flatAt(ext, 115), flatAt(ext, 105 + 16.18)];
const ch = build('fibchannel', [A(0, 100), A(10, 110), A(5, 95)]);
// The base runs 100 -> 110; the third click sits 10 below it, so level 1 runs 90 -> 100.
out.fibchannel = [lines(ch).some(l => near(l.a[1], g.y(90)) && near(l.b[1], g.y(100))), lines(ch).some(l => near(l.a[1], g.y(100 - 6.18)) && near(l.b[1], g.y(110 - 6.18)))];
const tz = build('fibtime', [A(10, 100), A(13, 100)]);
out.fibtime = [0, 1, 2, 3, 5, 8, 13].map(n => uprightAt(tz, 10 + 3 * n));
const tt = build('fibtrendtime', [A(0, 100), A(10, 110), A(20, 105)]);
out.fibtrendtime = [uprightAt(tt, 20), uprightAt(tt, 26.18), uprightAt(tt, 30), uprightAt(tt, 40)];

// ---- pitchforks ----
const P3 = [A(0, 100), A(10, 120), A(20, 90)];
out.origins = ['pitchfork', 'schiff', 'mschiff'].map(k => { const o = T.pitchforkOrigin(k, P3); return [o.i, o.p]; });
const pf = build('pitchfork', P3);
const median = lines(pf)[0];
out.median_through_middle = through(median, [g.x(15), g.y(105)]) && near(median.a[0], g.x(0)) && near(median.a[1], g.y(100));
const sch = build('schiff', P3);
out.schiff_median = through(lines(sch)[0], [g.x(15), g.y(105)]) && near(lines(sch)[0].a[1], g.y(110));
// The level-1 tines run through the second and third clicks, parallel to the median.
out.tines = lines(pf).filter(l => near(l.a[0], g.x(10)) && near(l.a[1], g.y(120)) || near(l.a[0], g.x(20)) && near(l.a[1], g.y(90))).length >= 2;

// ---- channels ----
let n = 0, sx = 0, sy = 0, sxx = 0, sxy = 0;
for (let i = 20; i <= 80; i++) { n++; sx += i; sy += bars[i][4]; sxx += i * i; sxy += i * bars[i][4]; }
const b = (n * sxy - sx * sy) / (n * sxx - sx * sx), a = (sy - b * sx) / n;
const fit = T.regression(bars, 20, 80);
out.regression = near(fit.a, a, 1e-9) && near(fit.b, b, 1e-9) && fit.sd > 0 && fit.r >= -1 && fit.r <= 1;
const reg = build('regression', [A(20, 0), A(80, 0)]);
out.regression_lines = lines(reg).some(l => near(l.a[1], g.y(a + b * 20)) && near(l.b[1], g.y(a + b * 80)))
	&& lines(reg).some(l => near(l.a[1], g.y(a + b * 20 + 2 * fit.sd)));
const dj = build('disjoint', [A(0, 100), A(10, 110), A(0, 90)]);
out.disjoint = near(dj.handles[3][0], g.x(10)) && near(dj.handles[3][1], g.y(80));
const par = build('channel', [A(0, 100), A(10, 110), A(5, 115)]);
out.channel = lines(par).some(l => near(l.a[1], g.y(110)) && near(l.b[1], g.y(120)));

// ---- Gann ----
const fan = build('gannfan', [A(0, 100), A(10, 110)]);
out.gannfan = [1, 2, 0.5].map(k => lines(fan).some(l => through(l, [g.x(10), g.y(100 + 10 * k)]) && near(l.a[0], g.x(0))));
const pts = [{ t: 60, p: 100 }, { t: 60 * 11, p: 103 }];
const st = { ratio: 0.5 };
T.TOOLS.gannfixed.constrain(pts, st, { indexOfTime: t => t / 60 - 1, ppb: () => 9 });
out.gannfixed = pts[1].p;

// ---- info line ----
const info = build('info', [A(0, 100), A(10, 110)]);
out.info = info.prims.filter(p => p.k === 'box')[0].lines.slice(0, 2);

// ---- forecasting ----
// Bars by hand: [t, o, h, l, c, v].
const hb = (o, h, l, c, v) => [0, o, h, l, c, v];
const trade = [hb(100, 101, 99, 100, 10), hb(100, 103, 99.5, 102, 10), hb(102, 106, 101, 105, 10), hb(105, 105, 96, 97, 10)];
out.outcome = [
	T.tradeOutcome(trade, 0, 3, 105, 98, true),     // the target is reached on bar 2
	T.tradeOutcome(trade, 0, 3, 110, 99.6, true),   // the stop is reached first, on bar 1
	T.tradeOutcome(trade, 1, 3, 106, 96, true),     // from bar 1: bar 2 reaches the target at 106
	T.tradeOutcome(trade, 0, 3, 120, 90, true),     // neither: open at the last close
	T.tradeOutcome([hb(100, 100, 100, 100, 1), hb(100, 111, 89, 100, 1)], 0, 1, 110, 90, true), // both on one bar: stopped
	T.tradeOutcome(trade, 0, 3, 98, 104, false)     // a short: the stop at 104 is reached on bar 2
].map(o => o && [o.closed, o.i, o.price]);
out.qty = [T.positionQty(1000, 25, 100, 98), T.positionQty(1000, 1, 100, 50)];
out.forecast = [T.forecastState(trade, 0, 3, 105.5, true), T.forecastState(trade, 0, 3, 107, true), T.forecastState(trade, 0, 9, 107, true), T.forecastState(trade, 0, 3, 96.5, false)];
out.pattern = [T.patternCopy(trade, 1, 2, 50, false, false), T.patternCopy(trade, 1, 2, 50, true, false), T.patternCopy(trade, 1, 2, 50, false, true)];
let pv = 0, vv = 0;
const vw = T.anchoredVwap(bars, 50, 120);
for (let i = 50; i <= 120; i++) { pv += (bars[i][2] + bars[i][3] + bars[i][4]) / 3 * bars[i][5]; vv += bars[i][5]; }
out.avwap = vw.length === 71 && vw[0][0] === 50 && near(vw[70][1], pv / vv, 1e-9);
const vbars = bars.map((b, i) => [b[0], b[1], b[2], b[3], b[4], 100 + (i * 37) % 900]);
const prof = T.volumeProfile(vbars, 20, 120, 24, 70);
let want = 0; for (let i = 20; i <= 120; i++) { want += vbars[i][5]; }
const rowSum = r => prof.up[r] + prof.down[r];
let inVa = 0; for (let r = prof.vaLo; r <= prof.vaHi; r++) { inVa += rowSum(r); }
const busiest = Math.max(...prof.up.map((u, r) => rowSum(r)));
out.profile = [near(prof.total, want, 1e-6), near(rowSum(prof.poc), busiest), inVa >= 0.7 * want && prof.vaLo <= prof.poc && prof.poc <= prof.vaHi, prof.up.length];
const long = T.TOOLS.long.expand([{ t: 600, p: 100 }], {}, { priceSpan: () => 50, barW: () => 10, indexOfTime: t => t / 60 - 1, timeOfIndex: i => 60 * (i + 1), bars: () => bars });
out.long_expand = long;
const dpr = build('datepricerange', [A(10, 100), A(20, 95)]);
out.datepricerange = dpr.prims.filter(p => p.k === 'box')[0].lines.slice(0, 2);

// ---- patterns ----
const xabcd = [A(0, 100), A(10, 110), A(20, 104), A(30, 109), A(40, 101)];
out.xabcd = T.ORDER && build('xabcd', xabcd).prims.filter(p => p.k === 'box').map(p => p.lines[0]);
out.xabcd_labels = build('xabcd', xabcd).prims.filter(p => p.k === 'text').map(p => [p.text, p.base]);
out.cypher = build('cypher', xabcd).prims.filter(p => p.k === 'box').map(p => p.lines[0]);
out.triangle = [T.trianglePoint([A(0, 110), A(5, 100), A(20, 108), A(25, 102)]), T.trianglePoint([A(0, 110), A(5, 100), A(20, 112), A(25, 98)])];
const hs = build('headshoulders', [A(0, 100), A(10, 105), A(15, 102), A(20, 110), A(25, 104), A(30, 106), A(40, 100)]);
const neck = hs.prims.filter(p => p.k === 'line')[0];
out.neckline = [neck.a, neck.b];
out.hs_labels = hs.prims.filter(p => p.k === 'text').map(p => p.text);
const drives = build('threedrives', [A(0, 105), A(5, 100), A(10, 110), A(15, 105), A(20, 115), A(25, 110), A(30, 120)]).prims;
out.drives = [drives.filter(p => p.k === 'box').map(p => p.lines[0]), drives.filter(p => p.k === 'text').map(p => [p.text, p.base])];
out.waves = ['cycle', 'primary', 'intermediate', 'minor', 'minute', 'minuette'].map(d => [T.waveLabel(d, 4), T.waveLabel(d, 'B')]);
out.impulse = build('elliottimpulse', [A(0, 100), A(5, 105), A(8, 102), A(15, 112), A(18, 108), A(25, 115)], { degree: 'minor' }).prims.filter(p => p.k === 'text').map(p => [p.text, p.base]);
out.cyclic = build('cycliclines', [A(10, 100), A(25, 100)]).prims.filter(p => p.k === 'line' && !p.nohit).map(p => p.a[0]);
out.sine = [T.sineY(0, 0, 50, 100, 20), T.sineY(50, 0, 50, 100, 20), T.sineY(100, 0, 50, 100, 20), T.sineY(25, 0, 50, 100, 20)].map(v => Math.round(v * 1000) / 1000);

// ---- Brushes, arrows and shapes ----
// The helper a tool's expand() and dragHandle() get, on the same bars.
const h = { indexOfTime: t => t / 60 - 1, timeOfIndex: i => 60 * (i + 1), priceSpan: () => 100 };
const S = (i, p) => ({ t: 60 * (i + 1), p });
const rect = [S(0, 100), S(10, 110)];
T.TOOLS.rectangle.dragHandle(rect, 2, S(4, 90));
out.rect_corner = rect;
out.rotated = build('rotatedrect', [A(0, 100), A(10, 100), A(5, 105)]).prims.find(p => p.k === 'path').pts;
const ell = build('ellipse', [A(0, 100), A(20, 100), A(10, 103)]).prims[0];
out.ellipse = [ell.cx, ell.cy, ell.rx, ell.ry];
const arcUp = build('arc', [A(0, 100), A(20, 100), A(10, 103)]).prims[0];
const arcDown = build('arc', [A(0, 100), A(20, 100), A(10, 97)]).prims[0];
out.arc = [near(arcUp.a0, Math.PI) && near(arcUp.a1, 2 * Math.PI), near(arcDown.a0, 0) && near(arcDown.a1, Math.PI), arcUp.ry];
out.curve_new = T.TOOLS.curve.expand([S(0, 100), S(20, 100)], {}, h)[2];
const curve = [S(0, 100), S(20, 100), S(10, 105)];
T.TOOLS.curve.dragHandle(curve, 2, S(10, 110), h);
out.curve_drag = [curve[2], build('curve', curve.map(q => A(q.t / 60 - 1, q.p))).handles[2]];
const up = build('arrowmarkup', [A(10, 100)]).prims[0].pts;
const down = build('arrowmarkdown', [A(10, 100)]).prims[0].pts;
out.marks = [up[0], up[3][1] > up[0][1], down[3][1] < down[0][1]];
const polyOpen = build('polyline', [A(0, 100), A(5, 110), A(10, 100)]);
const polyShut = build('polyline', [A(0, 100), A(5, 110), A(10, 100)], { closed: true });
out.polyline = [polyOpen.prims.some(p => p.k === 'fill'), polyOpen.prims.find(p => p.k === 'path').closed, polyShut.prims.some(p => p.k === 'fill'), polyShut.prims.find(p => p.k === 'path').closed];
out.many = ['brush', 'highlighter', 'path', 'polyline', 'ghostfeed'].map(k => [T.TOOLS[k].anchors, T.TOOLS[k].clicks === Infinity]);

const ghost = T.ghostCandles([A(0, 100), A(4, 104), A(6, 100)]);
out.ghost = [ghost.map(c => c.i), ghost.map(c => Math.round(c.c * 1000) / 1000), ghost.every((c, n) => n === 0 || near(c.o, ghost[n - 1].c)), ghost.every(c => c.h >= Math.max(c.o, c.c) && c.l <= Math.min(c.o, c.c))];
console.log(JSON.stringify(out));
JS;

$dir = harness_scratch_dir('markets_tools');
file_put_contents("$dir/driver.js", $driver);
file_put_contents("$dir/kinds.json", json_encode(MarketDrawing::KINDS));
$raw = (string)shell_exec('node ' . escapeshellarg("$dir/driver.js") . ' ' . escapeshellarg($js_dir) . ' ' . escapeshellarg("$dir/kinds.json") . ' 2>&1');
$r = json_decode($raw, true);

section('The tool list runs under node');
check(is_array($r), 'markets-tools.js loads and the driver finishes', substr($raw, 0, 2000));
$r = is_array($r) ? $r : array();
$is = function (string $key, $want, string $label) use ($r) {
	$got = $r[$key] ?? null;
	check($got === $want, $label, $key . ' = ' . json_encode($got) . ', wanted ' . json_encode($want));
};

$is('all_build', array(), 'Every tool draws from its anchors, in finite coordinates');
$is('kinds_match', true, 'The server accepts exactly the page\'s kinds, each with the same number of anchors');

section('Fibonacci');
$is('fib', array(true, true, true, false), 'Retracement: level 0 on the second click, 1 on the first, 0.618 measured back from the second; 1.618 is off by default');
$is('fib_reverse', array(true, true), 'Reverse measures from the first click instead');
$is('fib_only_shown', array(true, false, 1), 'Only the levels switched on are drawn');
$is('fibext', array(true, true, true), 'Trend-based extension: the first move measured out from the third click');
$is('fibchannel', array(true, true), 'Fib channel: parallels at ratios of the third click\'s distance from the base');
$is('fibtime', array(true, true, true, true, true, true, true), 'Fib time zone: lines at Fibonacci multiples of the first span');
$is('fibtrendtime', array(true, true, true, true), 'Trend-based Fib time: ratios of the first span from the third click');

section('Pitchforks');
$is('origins', array(array(0, 100), array(0, 110), array(5, 110)), 'Andrews starts at the first click, Schiff halfway up to the second, modified Schiff halfway in time and price');
$is('median_through_middle', true, 'The median line runs from the origin through the middle of the second and third clicks');
$is('schiff_median', true, 'Schiff\'s median aims at the same middle point from its own origin');
$is('tines', true, 'The outer lines start at the second and third clicks');

section('Channels');
$is('regression', true, 'The regression line matches a least-squares fit of the closes done longhand');
$is('regression_lines', true, 'and is drawn with its band two deviations out');
$is('disjoint', true, 'The disjoint channel\'s second line mirrors the first');
$is('channel', true, 'The parallel channel\'s far line goes through the third click');

section('Gann and the info line');
$is('gannfan', array(true, true, true), 'Gann fan: 1x1 through the second click, 2x1 twice as steep, 1x2 half');
check(abs(($r['gannfixed'] ?? 0) - 105.0) < 1e-9, 'The fixed Gann square keeps the price per bar it was drawn with', json_encode($r['gannfixed'] ?? null));
$is('info', array('+10.00 (+10.00%)', '10 bars, 600s'), 'The info line shows the change, its percent, the bars and the time between');

section('Forecasting');
check(($r['outcome'] ?? null) === array(array(true, 2, 105), array(true, 1, 99.6), array(true, 2, 106), array(false, 3, 97), array(true, 1, 90), array(true, 2, 104)),
	'A trade closes on the first bar to reach its target or stop, a bar reaching both counts as stopped, and one reaching neither is open at the last close', json_encode($r['outcome'] ?? null));
$is('qty', array(125, 0.2), 'Quantity is the amount at risk over the distance to the stop, in whole shares when there is at least one');
$is('forecast', array('Success', 'Failure', null, 'Success'), 'A forecast succeeds when the price reaches it, fails when its time passes first, and waits until then');
$is('pattern', array(
	array(array(50, 53, 49.5, 52), array(52, 56, 51, 55)),
	array(array(50, 51, 46, 47), array(47, 48, 44.5, 45)),
	array(array(50, 50.5, 47, 48), array(48, 49, 44, 45))
), 'A bars pattern copies the bars to open at the new price; mirrored runs them backwards, flipped turns them upside down');
$is('ghost', array(array(1, 2, 3, 4, 5, 6), array(101, 102, 103, 104, 102, 100), true, true), 'A ghost feed draws a candle a bar along its path, each opening at the last close, its wicks outside its body');
$is('long_expand', array(array('t' => 600, 'p' => 100), array('t' => 1560, 'p' => 107.5), array('t' => 1560, 'p' => 92.5)), 'A long position starts with its target and stop 15% of the visible prices away and sixteen bars wide');
$is('datepricerange', array('−5.00 (−5.00%)', '10 bars, 600s'), 'The date and price range shows the change and the bars and time between');

section('Volume-based');
$is('avwap', true, 'Anchored VWAP matches the typical price weighted by volume, summed longhand from the anchor');
$is('profile', array(true, true, true, 24), 'The volume profile holds every bar\'s volume, its point of control is the busiest row, and its value area holds 70% around it');

section('Patterns');
$is('xabcd', array('0.6', '0.833', '1.6', '0.9'), 'XABCD measures AB of XA, BC of AB, CD of BC and AD of XA');
$is('xabcd_labels', array(array('X', 'top'), array('A', 'bottom'), array('B', 'top'), array('C', 'bottom'), array('D', 'top')), 'Each point is named above a high and below a low');
$is('cypher', array('0.6', '0.9', '0.889'), 'Cypher measures AB of XA, XC of XA and CD of XC');
$is('triangle', array(52.5, 25), 'A triangle\'s sides run to where they meet ahead of D, or only to D when they spread apart');
$is('neckline', array(array(100, -490), array(500, -570)), 'The head and shoulders neckline runs through the two troughs out to the first and last points');
$is('hs_labels', array('Left Shoulder', 'Head', 'Right Shoulder'), 'Head and shoulders names its shoulders and head');
$is('drives', array(array('0.5', '2', '0.5', '2'), array(array('1', 'bottom'), array('A', 'top'), array('2', 'bottom'), array('C', 'top'), array('3', 'bottom'))), 'Three drives starts with a lead-in, then names drives 1 2 3 and pullbacks A and C, each measured against the leg before');
$is('waves', array(array('IV', 'B'), array('④', 'Ⓑ'), array('(4)', '(B)'), array('4', 'B'), array('(iv)', '(b)'), array('iv', 'b')), 'Elliott labels are written in each degree\'s notation');
$is('impulse', array(array('1', 'bottom'), array('2', 'top'), array('3', 'bottom'), array('4', 'top'), array('5', 'bottom')), 'An impulse wave numbers its five points, the start unlabelled');
$is('cyclic', array(200, 350, 500, 650, 800, 950, 1100), 'Cyclic lines repeat the interval from the first click to the right edge');
$is('sine', array(120, 80, 120, 100), 'The sine line peaks at the first click and troughs half a wave later');

section('Brushes, arrows and shapes');
$is('rect_corner', array(array('t' => 300, 'p' => 100), array('t' => 660, 'p' => 90)), 'A rectangle\'s corner handle moves the time of one corner and the price of the other');
$is('rotated', array(array(100, -500), array(200, -500), array(200, -550), array(100, -550)), 'A rotated rectangle\'s far side runs through the third click, parallel to the first two');
$is('ellipse', array(200, -500, 100, 30), 'An ellipse is centred between the first two clicks, its other axis reaching the third');
$is('arc', array(true, true, 30), 'An arc bulges to the side of the third click, as far as it lies from the first two');
$is('curve_new', array('t' => 660, 'p' => 105), 'A new curve bows up halfway along, by half its height or a twentieth of the visible prices');
$is('curve_drag', array(array('t' => 660, 'p' => 120), array(200, -600)), 'Dragging a curve\'s handle makes it pass through where the handle was let go');
$is('marks', array(array(200, -500), true, true), 'An arrow mark points at its click: up from below, down from above');
$is('polyline', array(false, false, true, true), 'A polyline is open and unfilled until closed on its first point');
$is('many', array(array(0, true), array(0, true), array(0, true), array(0, true), array(0, true)), 'The brushes, path, polyline and ghost feed take any number of points');

harness_finish();
