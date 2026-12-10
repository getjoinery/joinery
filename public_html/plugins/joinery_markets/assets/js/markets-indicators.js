/**
 * Joinery Markets — the built-in indicators.
 *
 * Each entry says what the indicator is called, what the member can set, how
 * its numbers are computed (from markets-math.js) and what the chart draws.
 * A new indicator is a new entry here; nothing else needs to know about it.
 *
 * An entry:
 *   name      shown in the Indicators menu
 *   pane      'price' draws over the candles, 'own' gets a pane underneath
 *   multiple  may the member add more than one
 *   params    [{ key, label, type: int|float|select|bool|color, def, min, max, options }]
 *   title(p)  the legend text for one instance
 *   compute(ctx, p)  -> whatever draw() and values() need
 *       ctx: { bars, daily, lastPrice, today, interval, extended }
 *   plots(p, out)    -> what to draw (see markets-chart.js for the kinds)
 *   values(p, out, i) -> [{ text, color }] the legend numbers at bar i
 *   range(p)  optional fixed scale for an 'own' pane: { min, max }
 *
 * No page access here: the file loads under node for tests.
 *
 * @version 1.1.0
 */
(function (root) {
	'use strict';

	var JM = root.JoineryMarkets = root.JoineryMarkets || {};
	var M = JM.math || (typeof require !== 'undefined' ? require('./markets-math.js') : null);

	var SOURCES = { close: 'Close', open: 'Open', high: 'High', low: 'Low', hl2: '(H+L)/2', hlc3: '(H+L+C)/3', ohlc4: '(O+H+L+C)/4' };
	var AVERAGES = { sma: 'Simple', ema: 'Exponential' };

	function fmt(value, digits) {
		return isNaN(value) || value === null || value === undefined ? '–' : value.toFixed(digits === undefined ? 2 : digits);
	}

	var defs = {};

	// ---- Moving average ------------------------------------------------
	defs.ma = {
		name: 'Moving average',
		pane: 'price',
		multiple: true,
		params: [
			{ key: 'length', label: 'Length', type: 'int', def: 50, min: 1, max: 2000 },
			{ key: 'kind', label: 'Type', type: 'select', def: 'sma', options: AVERAGES },
			{ key: 'source', label: 'Source', type: 'select', def: 'close', options: SOURCES },
			{ key: 'color', label: 'Colour', type: 'color', def: '#f08c00' }
		],
		title: function (p) { return (p.kind === 'ema' ? 'EMA ' : 'MA ') + p.length + ' ' + p.source; },
		compute: function (ctx, p) {
			return { line: M.average(p.kind, M.source(ctx.bars, p.source), p.length) };
		},
		plots: function (p, out) {
			return [{ kind: 'line', data: out.line, color: p.color, width: 1.5, scale: true }];
		},
		values: function (p, out, i) {
			return [{ text: fmt(out.line[i]), color: p.color }];
		}
	};

	// ---- VWAP ------------------------------------------------------------
	defs.vwap = {
		name: 'VWAP',
		pane: 'price',
		multiple: true,
		params: [
			{ key: 'anchor', label: 'Starts over each', type: 'select', def: 'day',
				options: { day: 'Trading day', regular: 'Regular open (09:30)', week: 'Week', month: 'Month' } },
			{ key: 'source', label: 'Source', type: 'select', def: 'hlc3', options: SOURCES },
			{ key: 'band1', label: 'Band 1 (deviations, 0 = off)', type: 'float', def: 1, min: 0, max: 10 },
			{ key: 'band2', label: 'Band 2', type: 'float', def: 0, min: 0, max: 10 },
			{ key: 'band3', label: 'Band 3', type: 'float', def: 0, min: 0, max: 10 },
			{ key: 'color', label: 'Line colour', type: 'color', def: '#2f7de1' },
			{ key: 'bandColor', label: 'Band colour', type: 'color', def: '#4caf50' }
		],
		title: function (p) { return 'VWAP ' + p.source; },
		compute: function (ctx, p) {
			var out = M.vwap(ctx.bars, p.anchor, p.source);
			out.bands = [];
			[p.band1, p.band2, p.band3].forEach(function (mult) {
				if (!(mult > 0)) { return; }
				var upper = new Array(out.vwap.length);
				var lower = new Array(out.vwap.length);
				for (var i = 0; i < out.vwap.length; i++) {
					upper[i] = out.vwap[i] + mult * out.stdev[i];
					lower[i] = out.vwap[i] - mult * out.stdev[i];
				}
				out.bands.push({ upper: upper, lower: lower });
			});
			// The running sums start over at each anchor: the line must not be
			// drawn joined across that step.
			out.breaks = [];
			for (var j = 1; j < ctx.bars.length; j++) {
				var a = ctx.bars[j - 1][0], b = ctx.bars[j][0];
				var changed;
				if (p.anchor === 'week') {
					changed = M.weekKey(M.dayStart(a)) !== M.weekKey(M.dayStart(b));
				} else if (p.anchor === 'month') {
					changed = M.parts(a).m !== M.parts(b).m;
				} else {
					changed = M.dayStart(a) !== M.dayStart(b);
				}
				if (changed) { out.breaks.push(j); }
			}
			return out;
		},
		plots: function (p, out) {
			var plots = [];
			out.bands.forEach(function (band, n) {
				plots.push({ kind: 'band', upper: band.upper, lower: band.lower, color: p.bandColor,
					fill: n === 0 ? 0.08 : 0.04, breaks: out.breaks });
			});
			plots.push({ kind: 'line', data: out.vwap, color: p.color, width: 1.5, scale: true, breaks: out.breaks });
			return plots;
		},
		values: function (p, out, i) {
			var list = [{ text: fmt(out.vwap[i]), color: p.color }];
			if (out.bands.length) {
				list.push({ text: fmt(out.bands[0].upper[i]), color: p.bandColor });
				list.push({ text: fmt(out.bands[0].lower[i]), color: p.bandColor });
			}
			return list;
		}
	};

	// ---- Day average level ------------------------------------------------
	defs.dayavg = {
		name: 'Day average level',
		pane: 'price',
		multiple: true,
		needsDaily: true,
		params: [
			{ key: 'days', label: 'Days', type: 'int', def: 5, min: 1, max: 400 },
			{ key: 'includeToday', label: 'Count today, at the current price', type: 'bool', def: true },
			{ key: 'color', label: 'Colour', type: 'color', def: '#1848cc' }
		],
		title: function (p) { return p.days + ' day average'; },
		compute: function (ctx, p) {
			var level = M.dayAverage(ctx.daily || [], p.days, p.includeToday, ctx.lastPrice, ctx.today);
			var away = isNaN(level) || !level ? NaN : (ctx.lastPrice - level) / level * 100;
			return { level: level, away: away };
		},
		plots: function (p, out) {
			if (isNaN(out.level)) { return []; }
			return [{
				kind: 'level',
				value: out.level,
				color: p.color,
				label: p.days + ' DMA',
				note: isNaN(out.away) ? '' : (out.away >= 0 ? '+' : '') + out.away.toFixed(1) + '%',
				noteColor: out.away >= 0 ? '#1f9d55' : '#d64545'
			}];
		},
		values: function (p, out) {
			return [{ text: isNaN(out.level) ? 'not enough days' : fmt(out.level), color: p.color }];
		}
	};

	// ---- Volume --------------------------------------------------------------
	defs.volume = {
		name: 'Volume',
		pane: 'price',
		multiple: false,
		params: [],
		title: function () { return 'Vol'; },
		compute: function (ctx) {
			var data = new Array(ctx.bars.length);
			var up = new Array(ctx.bars.length);
			for (var i = 0; i < ctx.bars.length; i++) {
				data[i] = ctx.bars[i][5];
				up[i] = ctx.bars[i][4] >= ctx.bars[i][1];
			}
			return { data: data, up: up };
		},
		plots: function (p, out) {
			return [{ kind: 'volume', data: out.data, up: out.up }];
		},
		values: function (p, out, i) {
			var v = out.data[i];
			var text = isNaN(v) || v === undefined ? '–'
				: v >= 1e9 ? (v / 1e9).toFixed(2) + 'B'
				: v >= 1e6 ? (v / 1e6).toFixed(2) + 'M'
				: v >= 1e3 ? (v / 1e3).toFixed(2) + 'K' : String(v);
			return [{ text: text, color: out.up[i] ? '#1f9d55' : '#d64545' }];
		}
	};

	// ---- ADX trend strength -----------------------------------------------------
	var ADX_BANDS = [
		{ name: 'Weak', color: '#2f55d4' },
		{ name: 'Building', color: '#3aa856' },
		{ name: 'Strong', color: '#e6b800' },
		{ name: 'Very strong', color: '#e8590c' }
	];

	defs.adx = {
		name: 'ADX trend strength',
		pane: 'own',
		multiple: false,
		params: [
			{ key: 'diLength', label: 'Direction length', type: 'int', def: 14, min: 1, max: 500 },
			{ key: 'adxLength', label: 'ADX smoothing', type: 'int', def: 14, min: 1, max: 500 },
			{ key: 'building', label: 'Building from', type: 'float', def: 20, min: 0, max: 100 },
			{ key: 'strong', label: 'Strong from', type: 'float', def: 25, min: 0, max: 100 },
			{ key: 'veryStrong', label: 'Very strong from', type: 'float', def: 50, min: 0, max: 100 },
			{ key: 'tint', label: 'Tint the pane by direction', type: 'bool', def: true }
		],
		title: function (p) { return 'ADX ' + p.diLength + ' ' + p.adxLength; },
		band: function (p, value) {
			if (isNaN(value)) { return null; }
			return ADX_BANDS[value >= p.veryStrong ? 3 : value >= p.strong ? 2 : value >= p.building ? 1 : 0];
		},
		compute: function (ctx, p) {
			var out = M.adx(ctx.bars, p.diLength, p.adxLength);
			var len = out.adx.length;
			out.colors = new Array(len);
			out.tints = new Array(len);
			for (var i = 0; i < len; i++) {
				var band = defs.adx.band(p, out.adx[i]);
				out.colors[i] = band ? band.color : null;
				out.tints[i] = (!p.tint || isNaN(out.plusDI[i]) || isNaN(out.minusDI[i])) ? null
					: (out.plusDI[i] >= out.minusDI[i] ? 'rgba(46,160,90,0.10)' : 'rgba(214,69,69,0.10)');
			}
			return out;
		},
		plots: function (p, out) {
			var last = out.adx.length - 1;
			while (last >= 0 && isNaN(out.adx[last])) { last--; }
			var band = last >= 0 ? defs.adx.band(p, out.adx[last]) : null;
			var plots = [
				{ kind: 'background', colors: out.tints },
				{ kind: 'line', data: out.adx, colors: out.colors, color: ADX_BANDS[0].color, width: 2, scale: true }
			];
			if (band) {
				plots.push({ kind: 'tag', value: out.adx[last], text: band.name, color: band.color });
			}
			return plots;
		},
		values: function (p, out, i) {
			var band = defs.adx.band(p, out.adx[i]);
			return [{ text: fmt(out.adx[i]), color: band ? band.color : '#888' }];
		}
	};

	// ---- MACD ----------------------------------------------------------------
	defs.macd = {
		name: 'MACD',
		pane: 'own',
		multiple: false,
		params: [
			{ key: 'fast', label: 'Fast length', type: 'int', def: 12, min: 1, max: 500 },
			{ key: 'slow', label: 'Slow length', type: 'int', def: 26, min: 1, max: 500 },
			{ key: 'source', label: 'Source', type: 'select', def: 'close', options: SOURCES },
			{ key: 'signal', label: 'Signal length', type: 'int', def: 9, min: 1, max: 500 },
			{ key: 'kind', label: 'Average type', type: 'select', def: 'ema', options: AVERAGES },
			{ key: 'signalKind', label: 'Signal average type', type: 'select', def: 'ema', options: AVERAGES }
		],
		title: function (p) { return 'MACD ' + p.fast + ' ' + p.slow + ' ' + p.source + ' ' + p.signal; },
		compute: function (ctx, p) {
			var out = M.macd(M.source(ctx.bars, p.source), p.fast, p.slow, p.signal, p.kind, p.signalKind);
			out.colors = new Array(out.hist.length);
			for (var i = 0; i < out.hist.length; i++) {
				var h = out.hist[i];
				var prev = i > 0 ? out.hist[i - 1] : NaN;
				var growing = isNaN(prev) || Math.abs(h) >= Math.abs(prev);
				out.colors[i] = h >= 0 ? (growing ? '#26a69a' : '#a6dcd6') : (growing ? '#ef5350' : '#f7b1af');
			}
			return out;
		},
		plots: function (p, out) {
			return [
				{ kind: 'guides', levels: [{ value: 0, color: 'rgba(120,120,120,0.5)', dash: [3, 3] }] },
				{ kind: 'histogram', data: out.hist, colors: out.colors, scale: true },
				{ kind: 'line', data: out.macd, color: '#2f7de1', width: 1.3, scale: true },
				{ kind: 'line', data: out.signal, color: '#f08c00', width: 1.3, scale: true }
			];
		},
		values: function (p, out, i) {
			return [
				{ text: fmt(out.hist[i], 4), color: out.colors[i] || '#888' },
				{ text: fmt(out.macd[i], 4), color: '#2f7de1' },
				{ text: fmt(out.signal[i], 4), color: '#f08c00' }
			];
		}
	};

	// ---- RSI -----------------------------------------------------------------
	defs.rsi = {
		name: 'RSI',
		pane: 'own',
		multiple: false,
		params: [
			{ key: 'length', label: 'Length', type: 'int', def: 14, min: 1, max: 500 },
			{ key: 'source', label: 'Source', type: 'select', def: 'close', options: SOURCES },
			{ key: 'avgKind', label: 'Average of the RSI', type: 'select', def: 'sma',
				options: { none: 'None', sma: 'Simple', ema: 'Exponential' } },
			{ key: 'avgLength', label: 'Average length', type: 'int', def: 14, min: 1, max: 500 },
			{ key: 'upper', label: 'Upper line', type: 'float', def: 70, min: 50, max: 100 },
			{ key: 'lower', label: 'Lower line', type: 'float', def: 30, min: 0, max: 50 }
		],
		title: function (p) {
			return 'RSI ' + p.length + ' ' + p.source + (p.avgKind === 'none' ? '' : ' ' + p.avgKind.toUpperCase() + ' ' + p.avgLength);
		},
		range: function () { return { min: 0, max: 100 }; },
		compute: function (ctx, p) {
			var rsi = M.rsi(M.source(ctx.bars, p.source), p.length);
			return { rsi: rsi, avg: p.avgKind === 'none' ? null : M.average(p.avgKind, rsi, p.avgLength) };
		},
		plots: function (p, out) {
			var plots = [
				{ kind: 'zone', from: p.lower, to: p.upper, color: 'rgba(126,87,194,0.10)' },
				{ kind: 'guides', levels: [
					{ value: p.upper, color: 'rgba(120,120,120,0.55)', dash: [4, 3] },
					{ value: 50, color: 'rgba(120,120,120,0.30)', dash: [2, 4] },
					{ value: p.lower, color: 'rgba(120,120,120,0.55)', dash: [4, 3] }
				] },
				{ kind: 'line', data: out.rsi, color: '#7e57c2', width: 1.3 }
			];
			if (out.avg) {
				plots.push({ kind: 'line', data: out.avg, color: '#f08c00', width: 1.3 });
			}
			return plots;
		},
		values: function (p, out, i) {
			var list = [{ text: fmt(out.rsi[i]), color: '#7e57c2' }];
			if (out.avg) { list.push({ text: fmt(out.avg[i]), color: '#f08c00' }); }
			return list;
		}
	};

	// ------------------------------------------------------------------

	/** An instance's settings: the defaults, overlaid with what was saved, held to each one's limits. */
	function resolveParams(type, saved) {
		var def = defs[type];
		var out = {};
		if (!def) { return out; }
		def.params.forEach(function (param) {
			var value = saved && saved[param.key] !== undefined ? saved[param.key] : param.def;
			if (param.type === 'int' || param.type === 'float') {
				value = param.type === 'int' ? parseInt(value, 10) : parseFloat(value);
				if (isNaN(value)) { value = param.def; }
				if (param.min !== undefined && value < param.min) { value = param.min; }
				if (param.max !== undefined && value > param.max) { value = param.max; }
			} else if (param.type === 'bool') {
				value = value === true || value === 'true' || value === 1 || value === '1';
			} else if (param.type === 'select') {
				if (!Object.prototype.hasOwnProperty.call(param.options, value)) { value = param.def; }
			} else if (param.type === 'color') {
				if (!/^#[0-9a-fA-F]{3,8}$/.test(String(value))) { value = param.def; }
			}
			out[param.key] = value;
		});
		return out;
	}

	var LAYOUT_VERSION = 1;

	/** What a member who has never saved anything starts with. */
	function defaultLayout() {
		return {
			version: LAYOUT_VERSION,
			symbol: 'SPY',
			interval: '1m',
			extended: true,
			timezone: 'exchange',
			watchlistOpen: true,
			indicators: [
				{ id: 'i1', type: 'ma', params: { length: 50 } },
				{ id: 'i2', type: 'vwap', params: {} },
				{ id: 'i3', type: 'dayavg', params: { days: 5 } },
				{ id: 'i4', type: 'dayavg', params: { days: 200, color: '#8a5cf6' } },
				{ id: 'i5', type: 'volume', params: {} },
				{ id: 'i6', type: 'adx', params: {} },
				{ id: 'i7', type: 'macd', params: {} },
				{ id: 'i8', type: 'rsi', params: {} }
			],
			panes: {}
		};
	}

	var DEFAULT_WATCHLIST = ['SPY', 'QQQ', 'IWM', 'AAPL', 'MSFT', 'NVDA', 'TSLA', 'AMZN', 'GOOG', 'META'];

	/** A saved layout made safe to use: unknown indicators dropped, missing parts filled in. */
	function normalizeLayout(saved) {
		var base = defaultLayout();
		if (!saved || typeof saved !== 'object') { return base; }
		var out = {
			version: LAYOUT_VERSION,
			symbol: typeof saved.symbol === 'string' && saved.symbol ? saved.symbol : base.symbol,
			interval: M.INTERVALS[saved.interval] ? saved.interval : base.interval,
			extended: saved.extended !== false,
			timezone: saved.timezone === 'local' ? 'local' : 'exchange',
			watchlistOpen: saved.watchlistOpen !== false,
			indicators: [],
			// The drawing toolbar's choices; markets-sidebar.js reads them.
			tools: saved.tools && typeof saved.tools === 'object' && !Array.isArray(saved.tools) ? saved.tools : {},
			// An empty object comes back from storage as an empty list.
			panes: saved.panes && typeof saved.panes === 'object' && !Array.isArray(saved.panes) ? saved.panes : {}
		};
		var seen = {};
		(Array.isArray(saved.indicators) ? saved.indicators : base.indicators).forEach(function (item) {
			if (!item || !defs[item.type] || !item.id || seen[item.id]) { return; }
			if (!defs[item.type].multiple && seen['type:' + item.type]) { return; }
			seen[item.id] = seen['type:' + item.type] = true;
			out.indicators.push({ id: String(item.id), type: item.type, params: item.params && !Array.isArray(item.params) ? item.params : {}, hidden: !!item.hidden });
		});
		return out;
	}

	JM.indicators = {
		defs: defs,
		resolveParams: resolveParams,
		defaultLayout: defaultLayout,
		normalizeLayout: normalizeLayout,
		DEFAULT_WATCHLIST: DEFAULT_WATCHLIST,
		LAYOUT_VERSION: LAYOUT_VERSION
	};
	if (typeof module !== 'undefined' && module.exports) {
		module.exports = JM.indicators;
	}
})(typeof window !== 'undefined' ? window : globalThis);
