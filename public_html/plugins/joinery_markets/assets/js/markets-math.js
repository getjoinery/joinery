/**
 * Joinery Markets — the arithmetic.
 *
 * Everything here is a pure function of its arguments: no page, no clock, no
 * network. That is what lets the same file run under node in the test suite
 * (plugins/joinery_markets/tests/markets_math_test.php).
 *
 * Three groups:
 *   - the exchange's clock: which trading day an instant belongs to, which
 *     session, and where the bar slots of a day fall. The daylight-saving rule
 *     is the one includes/MarketSessions.php carries, so page and server agree.
 *   - bars: rolling 30-minute bars up into hours, counting slots between times.
 *   - indicators: moving averages, RSI, MACD, ADX, VWAP, day-average level.
 *
 * A bar is [t, o, h, l, c, v], t in epoch seconds UTC. A series is a plain
 * array of numbers the same length as the bars it came from, NaN where the
 * indicator has no value yet.
 *
 * @version 1.0.0
 */
(function (root) {
	'use strict';

	var M = {};

	// ------------------------------------------------------------------
	// The exchange's clock (New York)
	// ------------------------------------------------------------------

	M.PRE_OPEN = 14400;   // 04:00, seconds after exchange midnight
	M.OPEN = 34200;       // 09:30
	M.CLOSE = 57600;      // 16:00
	M.POST_CLOSE = 72000; // 20:00

	/** What the page calls an interval, the bars it asks the source for, and a bar's length. */
	M.INTERVALS = {
		'1m':  { label: '1m',  source: '1m',  seconds: 60 },
		'5m':  { label: '5m',  source: '5m',  seconds: 300 },
		'15m': { label: '15m', source: '15m', seconds: 900 },
		'30m': { label: '30m', source: '30m', seconds: 1800 },
		'1h':  { label: '1h',  source: '30m', seconds: 3600 },
		'4h':  { label: '4h',  source: '30m', seconds: 14400 },
		'D':   { label: 'D',   source: 'D',   seconds: 0 },
		'W':   { label: 'W',   source: 'W',   seconds: 0 }
	};

	M.isIntraday = function (key) {
		return M.INTERVALS[key].seconds > 0;
	};

	var offsetCache = {};

	/** New York's offset from UTC at an instant, in seconds (-14400 or -18000). */
	M.offset = function (ts) {
		var year = new Date(ts * 1000).getUTCFullYear();
		var edges = offsetCache[year];
		if (!edges) {
			// Second Sunday of March 02:00 standard (07:00 UTC) to first Sunday
			// of November 02:00 daylight (06:00 UTC).
			var march1 = new Date(Date.UTC(year, 2, 1)).getUTCDay();
			var startDay = 1 + ((7 - march1) % 7) + 7;
			var nov1 = new Date(Date.UTC(year, 10, 1)).getUTCDay();
			var endDay = 1 + ((7 - nov1) % 7);
			edges = offsetCache[year] = [
				Date.UTC(year, 2, startDay, 7) / 1000,
				Date.UTC(year, 10, endDay, 6) / 1000
			];
		}
		return (ts >= edges[0] && ts < edges[1]) ? -14400 : -18000;
	};

	/** The exchange day an instant falls on, as the epoch of that day's exchange midnight. */
	M.dayStart = function (ts) {
		var local = ts + M.offset(ts);
		var midnightLocal = local - (((local % 86400) + 86400) % 86400);
		var guess = midnightLocal - M.offset(ts);
		return midnightLocal - M.offset(guess);
	};

	/** Day of week (0 Sunday .. 6 Saturday) of an exchange day. */
	M.dayOfWeek = function (dayStart) {
		return new Date((dayStart + 43200 + M.offset(dayStart + 43200)) * 1000).getUTCDay();
	};

	M.isTradingDay = function (dayStart) {
		var dow = M.dayOfWeek(dayStart);
		return dow >= 1 && dow <= 5;
	};

	M.previousTradingDay = function (dayStart) {
		var d = dayStart;
		do { d = M.dayStart(d - 43200); } while (!M.isTradingDay(d));
		return d;
	};

	M.nextTradingDay = function (dayStart) {
		var d = dayStart;
		do { d = M.dayStart(d + 129600); } while (!M.isTradingDay(d));
		return d;
	};

	/** 'pre' | 'regular' | 'post' | 'closed' for an instant. */
	M.session = function (ts) {
		var day = M.dayStart(ts);
		if (!M.isTradingDay(day)) { return 'closed'; }
		var s = ts - day;
		if (s >= M.OPEN && s < M.CLOSE) { return 'regular'; }
		if (s >= M.PRE_OPEN && s < M.OPEN) { return 'pre'; }
		if (s >= M.CLOSE && s < M.POST_CLOSE) { return 'post'; }
		return 'closed';
	};

	/** Exchange-local calendar parts of an instant: { y, m (1-12), d, dow, minutes }. */
	M.parts = function (ts) {
		var d = new Date((ts + M.offset(ts)) * 1000);
		return {
			y: d.getUTCFullYear(),
			m: d.getUTCMonth() + 1,
			d: d.getUTCDate(),
			dow: d.getUTCDay(),
			minutes: d.getUTCHours() * 60 + d.getUTCMinutes()
		};
	};

	// ------------------------------------------------------------------
	// Bar slots: where bars open, by the clock
	// ------------------------------------------------------------------

	var slotOffsetsCache = {};

	/**
	 * Where an intraday interval's bars open within a day, as seconds after
	 * exchange midnight. Each session is cut from its own start, so hourly bars
	 * run 09:30, 10:30, ... in the regular session and 04:00, 05:00, ... before it.
	 */
	M.slotOffsets = function (key, extended) {
		var id = key + (extended ? '+' : '');
		if (slotOffsetsCache[id]) { return slotOffsetsCache[id]; }
		var seconds = M.INTERVALS[key].seconds;
		var out = [];
		var spans = extended
			? [[M.PRE_OPEN, M.OPEN], [M.OPEN, M.CLOSE], [M.CLOSE, M.POST_CLOSE]]
			: [[M.OPEN, M.CLOSE]];
		for (var i = 0; i < spans.length; i++) {
			for (var s = spans[i][0]; s < spans[i][1]; s += seconds) { out.push(s); }
		}
		slotOffsetsCache[id] = out;
		return out;
	};

	/** The bar a regular-or-extended instant belongs to on an intraday interval, or null outside every session. */
	M.slotContaining = function (ts, key, extended) {
		var day = M.dayStart(ts);
		if (!M.isTradingDay(day)) { return null; }
		var s = ts - day;
		var first = extended ? M.PRE_OPEN : M.OPEN;
		var last = extended ? M.POST_CLOSE : M.CLOSE;
		if (s < first || s >= last) { return null; }
		var anchor = s >= M.CLOSE ? M.CLOSE : (s >= M.OPEN ? M.OPEN : M.PRE_OPEN);
		var seconds = M.INTERVALS[key].seconds;
		return day + anchor + Math.floor((s - anchor) / seconds) * seconds;
	};

	/** When the bar opening at t closes. */
	M.slotEnd = function (t, key) {
		var seconds = M.INTERVALS[key].seconds;
		if (!seconds) {
			return M.dayStart(t) + M.CLOSE;
		}
		var day = M.dayStart(t);
		var s = t - day;
		var edge = s >= M.CLOSE ? M.POST_CLOSE : (s >= M.OPEN ? M.CLOSE : M.OPEN);
		return day + Math.min(s + seconds, edge);
	};

	/** The Monday-based week an exchange day belongs to, as a comparable number. */
	M.weekKey = function (dayStart) {
		return Math.round((dayStart - (M.dayOfWeek(dayStart) - 1) * 86400) / 86400);
	};

	/**
	 * The time of the slot `steps` slots after (or, negative, before) the slot
	 * that opens at t. Used for the empty room right of the newest bar, and for
	 * a drawing anchored outside the loaded bars.
	 */
	M.slotStep = function (t, steps, key, extended) {
		if (steps === 0) { return t; }
		var day = M.dayStart(t);
		if (key === 'D' || key === 'W') {
			var unit = key === 'W' ? 5 : 1;
			var n = Math.abs(steps) * unit;
			for (var k = 0; k < n; k++) {
				day = steps > 0 ? M.nextTradingDay(day) : M.previousTradingDay(day);
			}
			return day + M.OPEN;
		}
		var offsets = M.slotOffsets(key, extended);
		var per = offsets.length;
		var s = t - day;
		// Position of t within its day's slots (the last slot at or before it).
		var pos = 0;
		while (pos + 1 < per && offsets[pos + 1] <= s) { pos++; }
		var total = pos + steps;
		while (total >= per) { total -= per; day = M.nextTradingDay(day); }
		while (total < 0) { total += per; day = M.previousTradingDay(day); }
		return day + offsets[total];
	};

	/**
	 * How many slots lie between two slot times: positive when tb is later.
	 * The inverse of slotStep().
	 */
	M.slotsBetween = function (ta, tb, key, extended) {
		if (ta === tb) { return 0; }
		if (tb < ta) { return -M.slotsBetween(tb, ta, key, extended); }
		var dayA = M.dayStart(ta);
		var dayB = M.dayStart(tb);
		if (!M.isTradingDay(dayB)) { dayB = M.previousTradingDay(dayB); tb = dayB + 86399; }
		var days = 0;
		var d = dayA;
		while (d < dayB && days < 20000) { d = M.nextTradingDay(d); days++; }
		if (d > dayB) { days--; }
		if (key === 'D') { return days; }
		if (key === 'W') { return Math.round(days / 5); }
		var offsets = M.slotOffsets(key, extended);
		var posOf = function (t, day) {
			var s = t - day;
			var pos = 0;
			if (s < offsets[0]) { return 0; }
			while (pos + 1 < offsets.length && offsets[pos + 1] <= s) { pos++; }
			return pos;
		};
		return days * offsets.length + posOf(tb, dayB) - posOf(ta, dayA);
	};

	/**
	 * Roll 30-minute bars up into longer intraday bars (1h, 4h). Each session is
	 * cut from its own start, as slotOffsets() lays them out.
	 */
	M.rollUp = function (bars, key) {
		var seconds = M.INTERVALS[key].seconds;
		var out = [];
		var current = null;
		for (var i = 0; i < bars.length; i++) {
			var b = bars[i];
			var day = M.dayStart(b[0]);
			var s = b[0] - day;
			var anchor = s >= M.CLOSE ? M.CLOSE : (s >= M.OPEN ? M.OPEN : M.PRE_OPEN);
			var t = day + anchor + Math.floor((s - anchor) / seconds) * seconds;
			if (current && current[0] === t) {
				if (b[2] > current[2]) { current[2] = b[2]; }
				if (b[3] < current[3]) { current[3] = b[3]; }
				current[4] = b[4];
				current[5] += b[5];
			} else {
				current = [t, b[1], b[2], b[3], b[4], b[5]];
				out.push(current);
			}
		}
		return out;
	};

	/** Merge newer bars into a list by time: a bar with a known t replaces it, a later one is appended. */
	M.mergeBars = function (bars, fresh) {
		if (!fresh.length) { return bars; }
		var firstT = fresh[0][0];
		var cut = bars.length;
		while (cut > 0 && bars[cut - 1][0] >= firstT) { cut--; }
		return bars.slice(0, cut).concat(fresh);
	};

	/** Index of the last bar opening at or before t, or -1. */
	M.indexAtOrBefore = function (bars, t) {
		var lo = 0, hi = bars.length - 1, ans = -1;
		while (lo <= hi) {
			var mid = (lo + hi) >> 1;
			if (bars[mid][0] <= t) { ans = mid; lo = mid + 1; } else { hi = mid - 1; }
		}
		return ans;
	};

	// ------------------------------------------------------------------
	// Series
	// ------------------------------------------------------------------

	/** One number per bar: close, open, high, low, hl2, hlc3 or ohlc4. */
	M.source = function (bars, name) {
		var out = new Array(bars.length);
		for (var i = 0; i < bars.length; i++) {
			var b = bars[i];
			switch (name) {
				case 'open':  out[i] = b[1]; break;
				case 'high':  out[i] = b[2]; break;
				case 'low':   out[i] = b[3]; break;
				case 'hl2':   out[i] = (b[2] + b[3]) / 2; break;
				case 'hlc3':  out[i] = (b[2] + b[3] + b[4]) / 3; break;
				case 'ohlc4': out[i] = (b[1] + b[2] + b[3] + b[4]) / 4; break;
				default:      out[i] = b[4];
			}
		}
		return out;
	};

	function filled(n) {
		var out = new Array(n);
		for (var i = 0; i < n; i++) { out[i] = NaN; }
		return out;
	}

	function firstValid(values) {
		for (var i = 0; i < values.length; i++) {
			if (!isNaN(values[i])) { return i; }
		}
		return values.length;
	}

	/** Simple moving average over n values. Leading NaNs in the input are skipped. */
	M.sma = function (values, n) {
		var out = filled(values.length);
		var start = firstValid(values);
		var sum = 0;
		for (var i = start; i < values.length; i++) {
			sum += values[i];
			if (i - start >= n) { sum -= values[i - n]; }
			if (i - start >= n - 1) { out[i] = sum / n; }
		}
		return out;
	};

	/** A smoothing that starts from the simple average of the first n values and then weights each new value by alpha. */
	function smoothed(values, n, alpha) {
		var out = filled(values.length);
		var start = firstValid(values);
		var sum = 0;
		for (var i = start; i < values.length; i++) {
			if (i - start < n - 1) {
				sum += values[i];
			} else if (i - start === n - 1) {
				sum += values[i];
				out[i] = sum / n;
			} else {
				out[i] = alpha * values[i] + (1 - alpha) * out[i - 1];
			}
		}
		return out;
	}

	/** Exponential moving average: alpha = 2 / (n + 1). */
	M.ema = function (values, n) {
		return smoothed(values, n, 2 / (n + 1));
	};

	/** Wilder's smoothing: alpha = 1 / n. */
	M.rma = function (values, n) {
		return smoothed(values, n, 1 / n);
	};

	M.average = function (kind, values, n) {
		if (kind === 'ema') { return M.ema(values, n); }
		if (kind === 'rma') { return M.rma(values, n); }
		return M.sma(values, n);
	};

	// ------------------------------------------------------------------
	// Indicators
	// ------------------------------------------------------------------

	/** Relative strength index, Wilder's. */
	M.rsi = function (values, n) {
		var len = values.length;
		var gains = filled(len);
		var losses = filled(len);
		for (var i = 1; i < len; i++) {
			var change = values[i] - values[i - 1];
			if (isNaN(change)) { continue; }
			gains[i] = change > 0 ? change : 0;
			losses[i] = change < 0 ? -change : 0;
		}
		var up = M.rma(gains, n);
		var down = M.rma(losses, n);
		var out = filled(len);
		for (var j = 0; j < len; j++) {
			if (isNaN(up[j]) || isNaN(down[j])) { continue; }
			out[j] = down[j] === 0 ? 100 : (up[j] === 0 ? 0 : 100 - 100 / (1 + up[j] / down[j]));
		}
		return out;
	};

	/** MACD: fast average minus slow average, its signal line, and the gap between them. */
	M.macd = function (values, fast, slow, signal, kind, signalKind) {
		var a = M.average(kind || 'ema', values, fast);
		var b = M.average(kind || 'ema', values, slow);
		var len = values.length;
		var line = filled(len);
		for (var i = 0; i < len; i++) { line[i] = a[i] - b[i]; }
		var sig = M.average(signalKind || 'ema', line, signal);
		var hist = filled(len);
		for (var j = 0; j < len; j++) { hist[j] = line[j] - sig[j]; }
		return { macd: line, signal: sig, hist: hist };
	};

	/** Directional movement: ADX and the two directional lines. */
	M.adx = function (bars, diLength, adxLength) {
		var len = bars.length;
		var tr = filled(len);
		var plusDM = filled(len);
		var minusDM = filled(len);
		for (var i = 0; i < len; i++) {
			if (i === 0) {
				plusDM[0] = 0;
				minusDM[0] = 0;
				continue;
			}
			var b = bars[i];
			var p = bars[i - 1];
			tr[i] = Math.max(b[2] - b[3], Math.abs(b[2] - p[4]), Math.abs(b[3] - p[4]));
			var up = b[2] - p[2];
			var down = p[3] - b[3];
			plusDM[i] = (up > down && up > 0) ? up : 0;
			minusDM[i] = (down > up && down > 0) ? down : 0;
		}
		var range = M.rma(tr, diLength);
		var plus = M.rma(plusDM, diLength);
		var minus = M.rma(minusDM, diLength);
		var plusDI = filled(len);
		var minusDI = filled(len);
		var dx = filled(len);
		for (var j = 0; j < len; j++) {
			if (isNaN(range[j]) || isNaN(plus[j]) || isNaN(minus[j])) { continue; }
			plusDI[j] = range[j] === 0 ? 0 : 100 * plus[j] / range[j];
			minusDI[j] = range[j] === 0 ? 0 : 100 * minus[j] / range[j];
			var sum = plusDI[j] + minusDI[j];
			dx[j] = Math.abs(plusDI[j] - minusDI[j]) / (sum === 0 ? 1 : sum);
		}
		var smoothedDx = M.rma(dx, adxLength);
		var adx = filled(len);
		for (var k = 0; k < len; k++) { adx[k] = 100 * smoothedDx[k]; }
		return { adx: adx, plusDI: plusDI, minusDI: minusDI };
	};

	/**
	 * Volume-weighted average price from an anchor, with its volume-weighted
	 * standard deviation.
	 *
	 * anchor: 'day'      restarts at each exchange day's first bar
	 *         'regular'  restarts at each regular open; no value before it
	 *         'week'     restarts each week
	 *         'month'    restarts each month
	 */
	M.vwap = function (bars, anchor, sourceName) {
		var len = bars.length;
		var src = M.source(bars, sourceName || 'hlc3');
		var vwap = filled(len);
		var stdev = filled(len);
		var sumV = 0, sumPV = 0, sumPPV = 0;
		var bucket = null;
		var running = false;
		for (var i = 0; i < len; i++) {
			var t = bars[i][0];
			var day = M.dayStart(t);
			var id;
			if (anchor === 'week') {
				id = 'w' + M.weekKey(day);
			} else if (anchor === 'month') {
				var parts = M.parts(t);
				id = 'm' + parts.y + '-' + parts.m;
			} else {
				id = 'd' + day;
			}
			if (id !== bucket) {
				bucket = id;
				sumV = sumPV = sumPPV = 0;
				running = anchor !== 'regular';
			}
			if (anchor === 'regular' && !running && t - day >= M.OPEN) {
				running = true;
			}
			if (!running) { continue; }
			var v = bars[i][5];
			sumV += v;
			sumPV += src[i] * v;
			sumPPV += src[i] * src[i] * v;
			if (sumV > 0) {
				vwap[i] = sumPV / sumV;
				stdev[i] = Math.sqrt(Math.max(sumPPV / sumV - vwap[i] * vwap[i], 0));
			}
		}
		return { vwap: vwap, stdev: stdev };
	};

	/**
	 * The average of the last n daily closes, as one level.
	 *
	 * daily        daily bars, oldest first
	 * today        the exchange day the chart's newest bar belongs to (dayStart)
	 * lastPrice    the newest price
	 * includeToday count today, with the newest price standing in for its close
	 *
	 * NaN when there are fewer than n days to average.
	 */
	M.dayAverage = function (daily, n, includeToday, lastPrice, today) {
		var closes = [];
		for (var i = 0; i < daily.length; i++) {
			if (M.dayStart(daily[i][0]) < today) { closes.push(daily[i][4]); }
		}
		if (includeToday && !isNaN(lastPrice)) { closes.push(lastPrice); }
		if (closes.length < n) { return NaN; }
		var sum = 0;
		for (var j = closes.length - n; j < closes.length; j++) { sum += closes[j]; }
		return sum / n;
	};

	/** A line through two anchors, read at another position: straight in slot count, not clock time. */
	M.lineAt = function (i1, p1, i2, p2, i) {
		if (i1 === i2) { return p1; }
		return p1 + (p2 - p1) * (i - i1) / (i2 - i1);
	};

	// ------------------------------------------------------------------

	root.JoineryMarkets = root.JoineryMarkets || {};
	root.JoineryMarkets.math = M;
	if (typeof module !== 'undefined' && module.exports) {
		module.exports = M;
	}
})(typeof window !== 'undefined' ? window : globalThis);
