/**
 * Joinery Markets — the drawing tools: what each one is and what it draws.
 *
 * Every tool is a list of anchors the member clicks (a time and a price
 * each) and a build() that turns those anchors into shapes on screen. The
 * engine in markets-drawings.js places, selects, moves, styles, saves and
 * hit-tests drawings without knowing any one tool: it hands build() the
 * anchors already placed on screen and paints and hit-tests what comes back.
 *
 * build(P, s, g) is given
 *   P  the anchors: [{ i, p, x, y, t }]   i is the bar position, p the price
 *   s  the drawing's style, the tool's defaults filled in
 *   g  the chart: x(i), y(p), price(y), w, h (plot size), bars, fmt(price),
 *      span(t1, t2) (a time span as text), ppb (the price per bar that
 *      draws a square on screen)
 * and returns { prims: [...], handles: [[x, y], ...] (default: the anchors) }.
 *
 * The shapes (prims):
 *   line     a: [x, y], b: [x, y], color, width, dash
 *   path     pts: [[x, y], ...], closed, color, width, dash; alpha (see-through),
 *            round (round ends and joins), smooth (curved through the points)
 *   fill     pts: [[x, y], ...], color, alpha          (a filled polygon)
 *   ellipse  cx, cy, rx, ry, a0, a1, color, width, dash (an arc, radians);
 *            rot turns it, fillAlpha fills it
 *   text     x, y, text, color, align, base
 *   box      x, y, lines[], color, or bg and fg for a filled label;
 *            center: true centres it on x, anchor: top|middle|bottom on y
 * A shape with `nohit` is not picked by the mouse.
 *
 * Levels (Fibonacci ratios, Gann divisions) are stored on the drawing as
 * style.levels (and style.tlevels for a tool with a second, time-wise set),
 * each { v, on, c }: the ratio, whether it is drawn, its colour.
 *
 * A tool whose stored anchors outnumber its clicks (long and short position:
 * one click, three anchors) fills in the rest with expand(points, s, h).
 *
 * A tool with `many` takes any number of points: 'drag' records them as the
 * mouse is dragged (the brushes), 'click' adds one a click until a double
 * click or Enter (path, polyline). Its anchors are 0, as the server lists it.
 * A brush point may carry f, where it sits within its bar (-0.5 to 0.5), so
 * a stroke stays smooth however wide the bars are drawn.
 *
 * dragHandle(points, k, point, h) moves what handle k stands for, when that
 * is not simply anchor k; h is the same helper constrain() and expand() get.
 *
 * Tool groups and their order follow the left toolbar: the cursor group,
 * then Lines (lines, channels, pitchforks), then Fibonacci and Gann, then
 * Patterns (chart patterns, Elliott waves, cycles), then Forecasting
 * (forecasting, volume-based, measurers), then Brushes (brushes, arrows,
 * shapes).
 *
 * @version 1.3.1
 */
(function (root) {
	'use strict';

	var JM = root.JoineryMarkets = root.JoineryMarkets || {};

	var FAR = 100000;
	var BLUE = '#2962ff';
	var GREY = '#787b86';
	var PHI = (1 + Math.sqrt(5)) / 2;

	// ------------------------------------------------------------------
	// Level sets
	// ------------------------------------------------------------------

	function levels(list) {
		return list.map(function (l) { return { v: l[0], c: l[1], on: l[2] !== 0 }; });
	}

	var FIB = [
		[0, GREY], [0.236, '#f23645'], [0.382, '#ff9800'], [0.5, '#4caf50'], [0.618, '#089981'],
		[0.786, '#00bcd4'], [1, GREY], [1.618, BLUE], [2.618, '#f23645'], [3.618, '#9c27b0'], [4.236, '#e91e63'],
		[1.272, '#ff9800', 0], [1.414, '#f23645', 0], [2, '#089981', 0], [2.272, '#ff9800', 0], [2.414, '#4caf50', 0],
		[3, '#00bcd4', 0], [3.272, GREY, 0], [3.414, BLUE, 0], [4, '#f23645', 0], [4.272, '#9c27b0', 0],
		[4.414, '#e91e63', 0], [4.618, '#ff9800', 0], [4.764, '#089981', 0]
	];
	var FIB_TIMEZONE = [
		[0, BLUE], [1, BLUE], [2, BLUE], [3, BLUE], [5, BLUE], [8, BLUE], [13, BLUE], [21, BLUE], [34, BLUE], [55, BLUE], [89, BLUE]
	];
	var FIB_TREND_TIME = [
		[0, GREY], [0.382, '#f23645'], [0.5, '#81c784'], [0.618, '#4caf50'], [1, '#089981'], [1.382, '#00bcd4'],
		[1.618, GREY], [2, BLUE], [2.382, '#f23645'], [2.618, '#9c27b0'], [3, '#e91e63'], [3.618, '#ff9800', 0], [4.236, '#4caf50', 0]
	];
	var SPEED = [[0, GREY], [0.25, '#f23645'], [0.382, '#ff9800'], [0.5, '#4caf50'], [0.618, '#089981'], [0.75, '#00bcd4'], [1, GREY]];
	var FIB_ROUND = [
		[0.236, '#f23645'], [0.382, '#ff9800'], [0.5, '#4caf50'], [0.618, '#089981'], [0.786, '#00bcd4'], [1, GREY],
		[1.618, BLUE], [2.618, '#f23645'], [3.618, '#9c27b0'], [4.236, '#e91e63']
	];
	var WEDGE = [[0.236, '#f23645'], [0.382, '#ff9800'], [0.5, '#4caf50'], [0.618, '#089981'], [0.786, '#00bcd4'], [1, GREY]];
	var PITCHFORK = [
		[0.25, '#ffb74d', 0], [0.382, '#81c784', 0], [0.5, '#089981'], [0.618, '#089981', 0], [0.75, '#00bcd4', 0],
		[1, BLUE], [1.5, '#9575cd', 0], [1.75, '#ba68c8', 0], [2, '#f06292', 0]
	];
	var PITCHFAN = [[0.25, '#ffb74d'], [0.382, '#81c784'], [0.5, '#089981'], [0.618, '#089981'], [0.75, '#00bcd4'], [1, BLUE]];
	var GANN_BOX = [[0, GREY], [0.25, '#ff9800'], [0.382, '#00bcd4'], [0.5, '#4caf50'], [0.618, '#089981'], [0.75, BLUE], [1, GREY]];
	// A fan's ratio is price over time against the 1x1 line: 8 is 8x1, 0.125 is 1x8.
	var GANN_FAN = [
		[8, '#ff9800'], [4, '#4caf50'], [3, '#00bcd4'], [2, '#089981'], [1, BLUE],
		[0.5, '#9c27b0'], [1 / 3, '#e91e63'], [0.25, '#f23645'], [0.125, GREY]
	];
	var GANN_SQUARE = [[0, GREY], [1, '#ff9800'], [2, '#00bcd4'], [3, '#4caf50'], [4, '#089981'], [5, GREY]];
	// An arc a x b has the radius of the grid point a units along and b units up.
	var GANN_ARCS = [[1, 0], [1, 1], [1.5, 0], [2, 0], [2, 1], [3, 0], [3, 1], [4, 0], [4, 1], [5, 0], [5, 1]];

	/** The levels a drawing shows, smallest ratio first. */
	function shown(list) {
		return (list || []).filter(function (l) { return l && l.on && isFinite(l.v); })
			.slice().sort(function (a, b) { return a.v - b.v; });
	}

	function ratioText(v) {
		if (v >= 1) { return (Math.round(v * 1000) / 1000) + '/1'; }
		return '1/' + Math.round(1 / v);
	}

	function levelText(v) { return String(Math.round(v * 1000) / 1000); }

	// ------------------------------------------------------------------
	// Shape helpers
	// ------------------------------------------------------------------

	function pt(P) { return [P.x, P.y]; }
	function mid(a, b) { return [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2]; }

	/** A segment a-b carried out to the edges as asked. */
	function extend(a, b, left, right) {
		var dx = b[0] - a[0], dy = b[1] - a[1];
		var len = Math.sqrt(dx * dx + dy * dy);
		if (!len) { return [a, b]; }
		// "Left" and "right" are by time: whichever end is earlier is the left one.
		var aLeft = a[0] <= b[0];
		var extA = aLeft ? left : right;
		var extB = aLeft ? right : left;
		return [
			extA ? [a[0] - dx / len * FAR, a[1] - dy / len * FAR] : a,
			extB ? [b[0] + dx / len * FAR, b[1] + dy / len * FAR] : b
		];
	}

	function ray(a, through) { return extend(a, through, false, true)[1]; }

	function line(a, b, s, extra) {
		return Object.assign({ k: 'line', a: a, b: b, color: s.color, width: s.width, dash: s.dash }, extra || {});
	}

	function dashed(a, b) { return { k: 'line', a: a, b: b, color: GREY, width: 1, dash: 'dash', nohit: true }; }

	function fill(pts, color, s) {
		return { k: 'fill', pts: pts, color: color, alpha: s.fill === false ? 0 : 0.12 };
	}

	function text(x, y, value, color, align, base) {
		return { k: 'text', x: x, y: y, text: value, color: color, align: align || 'left', base: base || 'bottom' };
	}

	/** The price a line through a and b (in bar and price terms) has at bar i. */
	function priceOn(a, b, i) {
		if (b.i === a.i) { return a.p; }
		return a.p + (b.p - a.p) * (i - a.i) / (b.i - a.i);
	}

	/** Point at bar i and price p, on screen. */
	function at(g, i, p) { return [g.x(i), g.y(p)]; }

	// ------------------------------------------------------------------
	// Builders shared by several tools
	// ------------------------------------------------------------------

	function buildLine(P, s, g) {
		var a = pt(P[0]), b = pt(P[1]);
		var e = extend(a, b, s.extend_left, s.extend_right);
		var prims = [line(e[0], e[1], s)];
		if (s.text) { prims.push(text(b[0] + 6, b[1] - 4, s.text, s.color)); }
		return { prims: prims };
	}

	/** Horizontal lines at the given prices from x1 to x2, labelled and filled band to band. */
	function horizontalLevels(list, priceOf, x1, x2, s, g) {
		var prims = [];
		var lv = shown(list);
		var xl = Math.min(x1, x2), xr = Math.max(x1, x2);
		if (s.extend_left) { xl = -FAR; }
		if (s.extend_right) { xr = FAR; }
		lv.forEach(function (l, n) {
			var y = g.y(priceOf(l.v));
			if (n > 0) {
				var yPrev = g.y(priceOf(lv[n - 1].v));
				prims.push(fill([[xl, yPrev], [xr, yPrev], [xr, y], [xl, y]], l.c, s));
			}
		});
		lv.forEach(function (l) {
			var price = priceOf(l.v);
			var y = g.y(price);
			prims.push(line([xl, y], [xr, y], s, { color: l.c }));
			if (s.labels !== false) {
				var label = levelText(l.v) + (s.prices !== false ? ' (' + g.fmt(price) + ')' : '');
				prims.push(text(Math.max(xl, 0) + 4, y - 2, label, l.c));
			}
		});
		return prims;
	}

	/** Parallel copies of the line a-b, moved by `offset(v)` in price, from bar a.i to b.i. */
	function parallelLevels(list, a, b, offset, s, g) {
		var prims = [];
		var lv = shown(list);
		var ends = lv.map(function (l) {
			var d = offset(l.v);
			return extend(at(g, a.i, a.p + d), at(g, b.i, b.p + d), s.extend_left, s.extend_right);
		});
		lv.forEach(function (l, n) {
			if (n > 0) {
				prims.push(fill([ends[n - 1][0], ends[n - 1][1], ends[n][1], ends[n][0]], l.c, s));
			}
		});
		lv.forEach(function (l, n) {
			prims.push(line(ends[n][0], ends[n][1], s, { color: l.c }));
			if (s.labels !== false) {
				var left = a.i <= b.i ? at(g, a.i, a.p + offset(l.v)) : at(g, b.i, b.p + offset(l.v));
				prims.push(text(left[0] - 4, left[1], levelText(l.v), l.c, 'right', 'middle'));
			}
		});
		return prims;
	}

	/** Vertical lines at the given bar positions, full height, numbered along the bottom. */
	function verticalLevels(list, indexOf, s, g) {
		var prims = [];
		shown(list).forEach(function (l) {
			var x = g.x(indexOf(l.v));
			prims.push(line([x, 0], [x, g.h], s, { color: l.c }));
			if (s.labels !== false) { prims.push(text(x + 3, g.h - 4, levelText(l.v), l.c)); }
		});
		return prims;
	}

	/** Pitchfork origin by style. */
	function pitchforkOrigin(kind, P) {
		if (kind === 'schiff') { return { i: P[0].i, p: (P[0].p + P[1].p) / 2 }; }
		if (kind === 'mschiff' || kind === 'ipitchfork') { return { i: (P[0].i + P[1].i) / 2, p: (P[0].p + P[1].p) / 2 }; }
		return { i: P[0].i, p: P[0].p };
	}

	function buildPitchfork(kind) {
		return function (P, s, g) {
			var O = pitchforkOrigin(kind, P);
			var M = { i: (P[1].i + P[2].i) / 2, p: (P[1].p + P[2].p) / 2 };
			var o = at(g, O.i, O.p), m = at(g, M.i, M.p);
			var dir = [m[0] - o[0], m[1] - o[1]];
			var len = Math.sqrt(dir[0] * dir[0] + dir[1] * dir[1]) || 1;
			var far = function (start) { return [start[0] + dir[0] / len * FAR, start[1] + dir[1] / len * FAR]; };
			var prims = [];
			// Tines: through the point at ratio v from the middle of the chord to each end.
			var tine = function (v, side) {
				var end = side > 0 ? P[1] : P[2];
				return at(g, M.i + (end.i - M.i) * v, M.p + (end.p - M.p) * v);
			};
			var lv = shown(s.levels);
			var prevUp = m, prevDown = m;
			lv.forEach(function (l) {
				var up = tine(l.v, 1), down = tine(l.v, -1);
				prims.push(fill([prevUp, far(prevUp), far(up), up], l.c, s));
				prims.push(fill([prevDown, far(prevDown), far(down), down], l.c, s));
				prevUp = up;
				prevDown = down;
			});
			prims.push(line(o, far(o), s));
			lv.forEach(function (l) {
				[1, -1].forEach(function (side) {
					var start = tine(l.v, side);
					prims.push(line(start, far(start), s, { color: l.c }));
				});
			});
			prims.push(line(pt(P[1]), pt(P[2]), s));
			if (kind !== 'pitchfork') { prims.push(dashed(pt(P[0]), pt(P[1]))); }
			return { prims: prims };
		};
	}

	/** A Gann grid in a box from a to b, divided as the levels say (levels run 0 to `top`). */
	function gannSquare(P, s, g, a, b) {
		var prims = [];
		var lv = shown(s.levels);
		var top = lv.length ? Math.max.apply(null, lv.map(function (l) { return l.v; })) : 5;
		top = top || 5;
		var dx = b[0] - a[0], dy = b[1] - a[1];
		var gx = function (u) { return a[0] + dx * u / top; };
		var gy = function (u) { return a[1] + dy * u / top; };
		if (s.grid !== false) {
			lv.forEach(function (l) {
				prims.push(line([gx(l.v), a[1]], [gx(l.v), b[1]], s, { color: l.c }));
				prims.push(line([a[0], gy(l.v)], [b[0], gy(l.v)], s, { color: l.c }));
				if (s.labels !== false) {
					prims.push(text(gx(l.v), Math.max(a[1], b[1]) + 12, levelText(l.v), l.c, 'center'));
					prims.push(text(Math.min(a[0], b[0]) - 4, gy(l.v), levelText(l.v), l.c, 'right', 'middle'));
				}
			});
		}
		if (s.fans !== false) {
			shown(s.tlevels).forEach(function (l) {
				// A unit of time against `ratio` units of price, from the corner.
				var through = [a[0] + dx / top, a[1] + dy / top * l.v];
				var end = ray(a, through);
				prims.push(line(a, end, s, { color: l.c }));
				var label = l.v >= 1 ? [a[0] + dx / l.v, b[1]] : [b[0], a[1] + dy * l.v];
				if (s.labels !== false) { prims.push(text(label[0] + 3, label[1] - 3, ratioText(l.v), l.c)); }
			});
		}
		if (s.arcs !== false) {
			var ux = dx / top, uy = dy / top;
			GANN_ARCS.forEach(function (arc, n) {
				var r = Math.sqrt(arc[0] * arc[0] + arc[1] * arc[1]);
				var color = GANN_SQUARE[(n % (GANN_SQUARE.length - 1)) + 1][1];
				var a0 = dy < 0 ? -Math.PI / 2 : 0, a1 = dy < 0 ? 0 : Math.PI / 2;
				if (dx < 0) { a0 = dy < 0 ? Math.PI : Math.PI / 2; a1 = dy < 0 ? Math.PI * 1.5 : Math.PI; }
				prims.push({ k: 'ellipse', cx: a[0], cy: a[1], rx: Math.abs(ux) * r, ry: Math.abs(uy) * r, a0: a0, a1: a1, color: color, width: 1 });
			});
		}
		prims.push({ k: 'path', pts: [a, [b[0], a[1]], b, [a[0], b[1]]], closed: true, color: s.color, width: s.width, dash: s.dash });
		return prims;
	}

	// ------------------------------------------------------------------
	// Icons: 28 by 28, drawn in the current colour
	// ------------------------------------------------------------------

	function svg(body) {
		return '<svg viewBox="0 0 28 28" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.2" stroke-linecap="round" aria-hidden="true">' + body + '</svg>';
	}
	function dot(x, y) { return '<circle cx="' + x + '" cy="' + y + '" r="2" fill="#fff"/>'; }

	var ICON = {
		cross: svg('<path d="M14 4v8M14 16v8M4 14h8M16 14h8"/>'),
		dot: svg('<circle cx="14" cy="14" r="2.5" fill="currentColor"/>'),
		arrow: svg('<path d="M9 5l11 11h-6l3 7-2.5 1-3-7-4 4z" stroke-linejoin="round"/>'),
		eraser: svg('<path d="M6 19l9-11 7 6-8 9H9zM10 23h13M11 14l6 5"/>'),
		trend: svg('<path d="M7.5 20.5l13-13"/>' + dot(6, 22) + dot(22, 6)),
		ray: svg('<path d="M7.5 20.5L25 3"/>' + dot(6, 22) + dot(15, 13)),
		info: svg('<path d="M7.5 15.5l11-11"/>' + dot(6, 17) + dot(20, 3) + '<rect x="14" y="18" width="9" height="6" rx="1"/>'),
		extended: svg('<path d="M2 26L26 2"/>' + dot(9, 19) + dot(19, 9)),
		angle: svg('<path d="M6 21l14-12M6 21h17M14 21a8 8 0 0 0-2-5"/>' + dot(6, 21) + dot(20, 9)),
		hline: svg('<path d="M3 14h8.5M16.5 14H25"/>' + dot(14, 14)),
		hray: svg('<path d="M8.5 14H25"/>' + dot(6, 14)),
		vline: svg('<path d="M14 3v8.5M14 16.5V25"/>' + dot(14, 14)),
		cross_line: svg('<path d="M14 3v8.5M14 16.5V25M3 14h8.5M16.5 14H25"/>' + dot(14, 14)),
		channel: svg('<path d="M5 17L17 5M11 23L23 11"/>' + dot(5, 17) + dot(17, 5) + dot(17, 17)),
		regression: svg('<path d="M4 15L22 5M6 23L24 13" /><path d="M4 15l2 8M22 5l2 8" stroke-dasharray="2 2"/>' + dot(5, 19) + dot(23, 9)),
		flat: svg('<path d="M7 11l14-6M7 21h14"/>' + dot(5, 12) + dot(23, 4) + dot(5, 21) + dot(23, 21)),
		disjoint: svg('<path d="M7 11l15-7M7 17l15 7"/>' + dot(5, 12) + dot(23, 4) + dot(5, 16) + dot(23, 24)),
		pitchfork: svg('<path d="M4 23l9-9M9 9l15 15M13 14l11-5M9 9l5-5M18 18l6-3"/>' + dot(4, 23) + dot(9, 9) + dot(18, 18)),
		schiff: svg('<path d="M4 20h7M11 20l13-6M9 8l15 15M9 8l5-5M18 17l6-3"/>' + dot(4, 20) + dot(9, 8) + dot(18, 17)),
		mschiff: svg('<path d="M4 23l4-6M8 17l16-5M9 8l15 15M9 8l5-5M18 18l6-3"/>' + dot(4, 23) + dot(9, 8) + dot(18, 18)),
		ipitchfork: svg('<path d="M6 22l3-5M9 17l15-7M10 7l14 16M10 7l4-4M17 15l7-3"/>' + dot(6, 22) + dot(10, 7) + dot(17, 15) + '<path d="M9 23V6" stroke-dasharray="2 2"/>'),
		fib: svg('<path d="M3 6h22M3 11h22M3 16h22M3 22h22"/>' + dot(5, 22) + dot(23, 6)),
		fibext: svg('<path d="M3 15h22M3 19h22M3 23h22M5 10l7-6 4 4"/>' + dot(5, 10) + dot(12, 4) + dot(16, 8)),
		fibchannel: svg('<path d="M3 15L23 4M3 20L23 9M3 25l20-11"/>' + dot(5, 14) + dot(21, 5)),
		fibtime: svg('<path d="M5 4v20M10 4v20M13 4v20M18 4v20M24 4v20"/>' + dot(5, 14) + dot(10, 20)),
		fibfan: svg('<path d="M4 24L24 4M4 24L24 12M4 24L24 18M4 24L12 4M4 24L18 4M4 4v20h20"/>' + dot(4, 24) + dot(24, 4)),
		fibtrendtime: svg('<path d="M15 4v20M19 4v20M24 4v20M4 6l3 14 6-6"/>' + dot(4, 6) + dot(7, 20) + dot(13, 14)),
		fibcircles: svg('<circle cx="14" cy="14" r="10"/><circle cx="14" cy="14" r="6.5"/><circle cx="14" cy="14" r="3.5"/>'),
		fibspiral: svg('<path d="M13 15a2 2 0 1 1 3 0 5 5 0 0 1-7-5 8 8 0 0 1 14 7 11 11 0 0 1-13 8"/><path d="M14 15L24 5"/>' + dot(24, 5)),
		fibarcs: svg('<path d="M2 23a12 12 0 0 1 24 0M6 23a8 8 0 0 1 16 0M10 23a4 4 0 0 1 8 0"/>' + dot(14, 23) + dot(14, 11)),
		fibwedge: svg('<path d="M5 23L5 5M5 23h18M5 13a10 10 0 0 1 10 10M5 8a15 15 0 0 1 15 15M5 23l13-13"/>' + dot(5, 23)),
		pitchfan: svg('<path d="M4 22L24 4M4 22l20-8M4 22l20-2M4 22L14 4M20 4l4 16"/>' + dot(4, 22)),
		gannbox: svg('<path d="M4 4h20v20H4zM4 11h20M4 17h20M11 4v20M17 4v20"/>'),
		gannfixed: svg('<path d="M4 4h20v20H4zM4 24L24 4M4 24L24 14M4 24L14 4M4 14h20M14 4v20"/>' + dot(4, 24) + dot(24, 4)),
		gannsquare: svg('<path d="M4 4h20v20H4zM4 24L24 4M4 24L24 14M4 24L14 4M4 24a20 20 0 0 1 20-20"/>' + dot(4, 24) + dot(24, 4)),
		gannfan: svg('<path d="M4 24L24 4M4 24L24 12M4 24L24 19M4 24L12 4M4 24L18 4"/>' + dot(4, 24) + dot(24, 12)),
		xabcd: svg('<path d="M5 22L9 7l7 10 4-10 4 15M5 22l11-5M9 7l11 0"/>' + dot(5, 22) + dot(9, 7) + dot(16, 17) + dot(20, 7) + dot(24, 22)),
		cypher: svg('<path d="M5 22L9 7l7 10 4-12 4 17M9 7l11-2M5 22l11-5"/><path d="M11 24h3" stroke-width="1"/>' + dot(5, 22) + dot(9, 7) + dot(16, 17) + dot(20, 5) + dot(24, 22)),
		headshoulders: svg('<path d="M3 21l4-9 3 6 4-12 4 12 3-6 4 9M3 18h22"/>' + dot(7, 12) + dot(14, 6) + dot(21, 12)),
		abcd: svg('<path d="M5 21L10 7l8 9 5-11M5 21l13-5M10 7l13-2" stroke-dasharray="0"/>' + dot(5, 21) + dot(10, 7) + dot(18, 16) + dot(23, 5)),
		trianglepattern: svg('<path d="M4 5l5 17 6-13 4 9M4 5l21 10M9 22l16-7"/>' + dot(4, 5) + dot(9, 22) + dot(15, 9) + dot(19, 18)),
		threedrives: svg('<path d="M3 21l5-6 3 3 5-8 3 3 6-9"/>' + dot(8, 15) + dot(16, 10) + dot(25, 4)),
		elliottimpulse: svg('<path d="M3 22l5-8 4 4 6-10 3 4 4-6"/><text x="7" y="9" font-size="7" stroke="none" fill="currentColor">1</text><text x="23" y="6" font-size="7" stroke="none" fill="currentColor">5</text>'),
		elliottcorrect: svg('<path d="M4 8l7 12 5-6 8 10"/><text x="9" y="11" font-size="7" stroke="none" fill="currentColor">A</text><text x="20" y="13" font-size="7" stroke="none" fill="currentColor">C</text>'),
		elliotttriangle: svg('<path d="M3 20l5-10 4 8 4-6 4 4 5-4"/><text x="5" y="8" font-size="7" stroke="none" fill="currentColor">A</text><text x="22" y="10" font-size="7" stroke="none" fill="currentColor">E</text>'),
		elliottdouble: svg('<path d="M4 22l6-10 5 5 9-10"/><text x="7" y="9" font-size="7" stroke="none" fill="currentColor">W</text><text x="21" y="6" font-size="7" stroke="none" fill="currentColor">Y</text>'),
		elliotttriple: svg('<path d="M3 22l5-8 4 4 5-7 3 3 5-7"/><text x="5" y="11" font-size="7" stroke="none" fill="currentColor">W</text><text x="22" y="6" font-size="7" stroke="none" fill="currentColor">Z</text>'),
		cycliclines: svg('<path d="M5 4v20M11 4v20M17 4v20M23 4v20"/>' + dot(5, 14) + dot(11, 14)),
		timecycles: svg('<path d="M2 18a4 4 0 0 1 8 0a4 4 0 0 1 8 0a4 4 0 0 1 8 0"/>' + dot(2, 18) + dot(10, 18)),
		sineline: svg('<path d="M3 14c3-12 6-12 8 0s5 12 8 0 5-12 7-4"/>' + dot(7, 5) + dot(15, 23)),
		long: svg('<path d="M9 6h15M9 14h15M9 22h15"/><rect x="11" y="8" width="8" height="5" rx="0.5"/><path d="M14 9v3h2.5" stroke-width="1"/>' + dot(6, 14)),
		short: svg('<path d="M9 6h15M9 14h15M9 22h15"/><rect x="11" y="15" width="8" height="5" rx="0.5"/><path d="M16.5 16h-2.5v1.5h2.5v1.5H14" stroke-width="1"/>' + dot(6, 14)),
		forecast: svg('<path d="M6 8v12M10 5v16M14 9v10M5 11h2M9 9h2M13 12h2"/><path d="M19 9l5 8M24 17l-.5-3.5M24 17l-3-1.5" stroke-dasharray="2 1.5"/>' + dot(19, 9)),
		barspattern: svg('<path d="M5 7v12M9 5v16M13 9v10M17 6v14M21 8v12M25 11v8"/><path d="M4 10h2M8 8h2M12 12h2M16 9h2M20 11h2M24 13h2"/>'),
		ghostfeed: svg('<path d="M6 8v12M10 6v10M14 10v10M18 7v9M22 11v10" stroke-dasharray="2 1.5"/><path d="M4 11h4M8 9h4M12 13h4M16 10h4M20 14h4"/>'),
		sector: svg('<path d="M6 22V6a16 16 0 0 1 16 16z"/>' + dot(6, 22) + dot(6, 6) + dot(22, 22)),
		avwap: svg('<path d="M3 23C9 21 12 14 25 8"/><path d="M8 13v8M13 9v9M18 11v6M7 15h2M12 12h2M17 13h2"/>' + dot(3, 23)),
		fixedvp: svg('<path d="M5 4v20M23 4v20M5 8h9M5 12h13M5 16h6M5 20h10"/>' + dot(23, 4) + dot(5, 24)),
		anchoredvp: svg('<path d="M8 14h4M12 5v18M12 7h7M12 11h11M12 15h5M12 19h8"/>' + dot(6, 14)),
		pricerange: svg('<path d="M6 4h16M14 7v17M11 10l3-3 3 3M6 24h16"/>' + dot(6, 4) + dot(22, 24)),
		daterange: svg('<path d="M4 6v16M24 6v16M7 14h17M21 11l3 3-3 3"/>' + dot(4, 6) + dot(24, 22)),
		datepricerange: svg('<rect x="4" y="4" width="20" height="20"/><path d="M14 8v12M8 14h12M11 11l3-3 3 3M17 11l3 3-3 3"/>' + dot(4, 4) + dot(24, 24)),
		brush: svg('<path d="M4 22c2 1 5 0 6-3s3-4 5-2M14 15l9-10 1.5 1.5-8.5 10.5z"/>'),
		highlighter: svg('<path d="M8 19l3 3 12-12-3-3zM8 19l-3 5h6M14 10l3 3"/>'),
		arrowmarker: svg('<path d="M5 22l11-11-2.5-2.5L23 5l-3.5 9.5L17 12 7 24z" stroke-linejoin="round"/>'),
		arrowline: svg('<path d="M6 22L21 7M21 7h-6M21 7v6"/>' + dot(6, 22)),
		arrowmarkup: svg('<path d="M14 5l-8 8h5v10h6V13h5z" stroke-linejoin="round"/>'),
		arrowmarkdown: svg('<path d="M14 23l-8-8h5V5h6v10h5z" stroke-linejoin="round"/>'),
		rectangle: svg('<rect x="6" y="6" width="16" height="16"/>' + dot(6, 6) + dot(22, 6) + dot(22, 22) + dot(6, 22)),
		rotatedrect: svg('<path d="M4 15l9-9 11 9-9 9z"/>' + dot(4, 15) + dot(13, 6) + dot(24, 15) + dot(15, 24)),
		path: svg('<path d="M4 20l6-8 6 6 8-10M24 8h-4M24 8v4"/>' + dot(4, 20) + dot(10, 12) + dot(16, 18)),
		circle: svg('<circle cx="14" cy="14" r="10"/>' + dot(14, 14) + dot(24, 14)),
		ellipse: svg('<ellipse cx="14" cy="14" rx="11" ry="7"/>' + dot(3, 14) + dot(25, 14) + dot(14, 7) + dot(14, 21)),
		polyline: svg('<path d="M6 8l8-3 8 6-3 11-12-2z"/>' + dot(6, 8) + dot(14, 5) + dot(22, 11) + dot(19, 22) + dot(7, 20)),
		triangle: svg('<path d="M7 5v18h15z"/>' + dot(7, 5) + dot(7, 23) + dot(22, 23)),
		arc: svg('<path d="M5 22A11 11 0 0 1 21 6z"/>' + dot(5, 22) + dot(21, 6) + dot(9, 9)),
		curve: svg('<path d="M5 22Q8 4 23 6"/>' + dot(5, 22) + dot(23, 6)),
		doublecurve: svg('<path d="M6 23c0-6 8-3 8-9s8-3 8-9"/>' + dot(6, 23) + dot(22, 5)),
		measure: svg('<path d="M4 18l14-14 6 6-14 14z"/><path d="M8 14l2 2M11 11l3 3M14 8l2 2M17 5l3 3"/>'),
		magnet: svg('<path d="M8 4v10a6 6 0 0 0 12 0V4h-4v10a2 2 0 0 1-4 0V4zM8 8h4M16 8h4"/>'),
		magnet_strong: svg('<path d="M8 4v10a6 6 0 0 0 12 0V4h-4v10a2 2 0 0 1-4 0V4z" fill="currentColor" fill-opacity=".25"/><path d="M8 8h4M16 8h4"/>'),
		stay: svg('<path d="M6 21l3 1 12-12-4-4L5 18zM15 8l4 4"/><rect x="17" y="18" width="7" height="6" rx="1"/><path d="M18.5 18v-2a2 2 0 0 1 4 0v2"/>'),
		lock: svg('<rect x="8" y="13" width="12" height="10" rx="1.5"/><path d="M10.5 13V9.5a3.5 3.5 0 0 1 7 0V13"/>'),
		unlock: svg('<rect x="8" y="13" width="12" height="10" rx="1.5"/><path d="M10.5 13V9.5a3.5 3.5 0 0 1 7-1"/>'),
		eye: svg('<path d="M3 14s4-7 11-7 11 7 11 7-4 7-11 7S3 14 3 14z"/><circle cx="14" cy="14" r="3"/>'),
		eye_off: svg('<path d="M3 14s4-7 11-7 11 7 11 7-4 7-11 7S3 14 3 14z"/><circle cx="14" cy="14" r="3"/><path d="M5 23L23 5"/>'),
		trash: svg('<path d="M6 8h16M11 8V5h6v3M8 8l1 16h10l1-16M12 12v8M16 12v8"/>'),
		star: '<svg viewBox="0 0 18 18" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.2" aria-hidden="true"><path d="M9 2l2.1 4.4 4.8.6-3.5 3.3.9 4.8L9 12.8l-4.3 2.3.9-4.8L2.1 7l4.8-.6z" stroke-linejoin="round"/></svg>'
	};

	// ------------------------------------------------------------------
	// The tools
	// ------------------------------------------------------------------

	var TOOLS = {};
	var ORDER = [];

	function tool(key, spec) {
		spec.key = key;
		spec.kind = spec.kind || key;
		spec.clicks = spec.clicks || 2;
		// Anchors stored: more than the clicks when the tool fills in the rest (expand()).
		spec.anchors = spec.anchors || spec.clicks;
		// A tool drawn with any number of points (by dragging, or click after
		// click) stores as many as it was given: anchors 0, clicks without end.
		if (spec.many) { spec.clicks = Infinity; spec.anchors = 0; }
		spec.icon = ICON[spec.iconKey || key];
		spec.defaults = Object.assign({ color: BLUE, width: 1, dash: 'solid' }, spec.defaults || {});
		TOOLS[key] = spec;
		ORDER.push(key);
	}

	// ---- Lines -----------------------------------------------------------

	tool('trend', {
		kind: 'line', label: 'Trendline', group: 'lines', section: 'Lines', shortcut: 'Alt+T',
		settings: ['extend', 'text'], build: buildLine
	});
	tool('ray', {
		kind: 'line', label: 'Ray', group: 'lines', section: 'Lines',
		defaults: { extend_right: true }, settings: ['extend', 'text'], build: buildLine
	});
	tool('info', {
		label: 'Info line', group: 'lines', section: 'Lines', settings: ['extend', 'text'],
		build: function (P, s, g) {
			var out = buildLine(P, s, g);
			var dp = P[1].p - P[0].p;
			var pct = P[0].p ? dp / Math.abs(P[0].p) * 100 : 0;
			var bars = Math.round(P[1].i - P[0].i);
			var deg = Math.atan2(-(P[1].y - P[0].y), P[1].x - P[0].x) * 180 / Math.PI;
			var sign = dp >= 0 ? '+' : '−';
			out.prims.push({
				k: 'box', x: P[1].x + 10, y: P[1].y + 8, color: s.color,
				lines: [
					sign + g.fmt(Math.abs(dp)) + ' (' + sign + Math.abs(pct).toFixed(2) + '%)',
					bars + (Math.abs(bars) === 1 ? ' bar' : ' bars') + ', ' + g.span(P[0].t, P[1].t),
					'∠ ' + deg.toFixed(2) + '°'
				]
			});
			return out;
		}
	});
	tool('extended', {
		kind: 'line', label: 'Extended line', group: 'lines', section: 'Lines',
		defaults: { extend_left: true, extend_right: true }, settings: ['extend', 'text'], build: buildLine
	});
	tool('angle', {
		label: 'Trend angle', group: 'lines', section: 'Lines', settings: ['extend', 'text'],
		build: function (P, s, g) {
			var out = buildLine(P, s, g);
			var dx = P[1].x - P[0].x, dy = P[1].y - P[0].y;
			var len = Math.sqrt(dx * dx + dy * dy);
			var theta = Math.atan2(-dy, dx);
			var r = Math.min(40, len * 0.6);
			var dir = dx >= 0 ? 1 : -1;
			out.prims.push({ k: 'line', a: pt(P[0]), b: [P[0].x + dir * Math.max(len, 50), P[0].y], color: s.color, width: 1, dash: 'dash', nohit: true });
			// The arc runs the short way between the line and the level reference, in canvas angles.
			var a = Math.atan2(dy, dx);
			var ref = 0;
			if (dir < 0) { ref = Math.PI; if (a < 0) { a += 2 * Math.PI; } }
			out.prims.push({ k: 'ellipse', cx: P[0].x, cy: P[0].y, rx: r, ry: r, a0: Math.min(a, ref), a1: Math.max(a, ref), color: s.color, width: 1, nohit: true });
			out.prims.push(text(P[0].x + dir * (r + 6), P[0].y + (dy < 0 ? -4 : 14), (theta * 180 / Math.PI).toFixed(2) + '°', s.color, dir > 0 ? 'left' : 'right'));
			return out;
		}
	});
	tool('hline', {
		label: 'Horizontal line', group: 'lines', section: 'Lines', shortcut: 'Alt+H', clicks: 1, priceOnly: true,
		settings: ['text'],
		build: function (P, s, g) {
			var y = P[0].y;
			return {
				prims: [line([0, y], [g.w, y], s), text(g.w - 6, y - 3, (s.text ? s.text + '  ' : '') + g.fmt(P[0].p), s.color, 'right')],
				handles: [[g.w / 2, y]],
				priceTag: P[0].p
			};
		}
	});
	tool('hray', {
		label: 'Horizontal ray', group: 'lines', section: 'Lines', shortcut: 'Alt+J', clicks: 1, settings: ['text'],
		build: function (P, s, g) {
			var y = P[0].y;
			return {
				prims: [line([P[0].x, y], [FAR, y], s), text(g.w - 6, y - 3, (s.text ? s.text + '  ' : '') + g.fmt(P[0].p), s.color, 'right')],
				priceTag: P[0].p
			};
		}
	});
	tool('vline', {
		label: 'Vertical line', group: 'lines', section: 'Lines', shortcut: 'Alt+V', clicks: 1, settings: ['text'],
		build: function (P, s, g) {
			var x = P[0].x;
			var prims = [line([x, -FAR], [x, FAR], s)];
			if (s.text) { prims.push(text(x + 4, 16, s.text, s.color)); }
			return { prims: prims, handles: [[x, g.h / 2]], timeTag: P[0].t };
		}
	});
	tool('cross', {
		label: 'Crossline', group: 'lines', section: 'Lines', shortcut: 'Alt+C', clicks: 1, iconKey: 'cross_line', settings: ['text'],
		build: function (P, s, g) {
			var x = P[0].x, y = P[0].y;
			var prims = [line([x, -FAR], [x, FAR], s), line([-FAR, y], [FAR, y], s)];
			if (s.text) { prims.push(text(x + 4, y - 4, s.text, s.color)); }
			return { prims: prims, priceTag: P[0].p, timeTag: P[0].t };
		}
	});

	// ---- Channels ----------------------------------------------------------

	tool('channel', {
		label: 'Parallel channel', group: 'lines', section: 'Channels', clicks: 3,
		defaults: { fill: true, mid: true }, settings: ['extend', 'fill', 'mid', 'text'],
		build: function (P, s, g) {
			var d = P[2].p - priceOn(P[0], P[1], P[2].i);
			var base = extend(pt(P[0]), pt(P[1]), s.extend_left, s.extend_right);
			var a2 = at(g, P[0].i, P[0].p + d), b2 = at(g, P[1].i, P[1].p + d);
			var top = extend(a2, b2, s.extend_left, s.extend_right);
			var prims = [fill([base[0], base[1], top[1], top[0]], s.color, s), line(base[0], base[1], s), line(top[0], top[1], s)];
			if (s.mid !== false) {
				var m = extend(at(g, P[0].i, P[0].p + d / 2), at(g, P[1].i, P[1].p + d / 2), s.extend_left, s.extend_right);
				prims.push(line(m[0], m[1], s, { dash: 'dash', width: 1 }));
			}
			if (s.text) { prims.push(text(P[1].x + 6, P[1].y - 4, s.text, s.color)); }
			return { prims: prims, handles: [pt(P[0]), pt(P[1]), a2, b2] };
		},
		// The last two handles are the far line's ends; dragging either moves the far line.
		dragHandle: function (points, k, point, chart) {
			if (k < 2) { points[k] = point; return; }
			points[2] = point;
		}
	});
	tool('regression', {
		label: 'Regression trend', group: 'lines', section: 'Channels',
		defaults: { upper: 2, lower: 2, fill: true }, settings: ['extend', 'deviation', 'fill'],
		build: function (P, s, g) {
			var from = Math.max(0, Math.round(Math.min(P[0].i, P[1].i)));
			var to = Math.min(g.bars.length - 1, Math.round(Math.max(P[0].i, P[1].i)));
			var fit = JM.tools.regression(g.bars, from, to);
			if (!fit) { return { prims: [line(pt(P[0]), pt(P[1]), s)] }; }
			var at2 = function (i, k) { return at(g, i, fit.a + fit.b * i + k * fit.sd); };
			var mk = function (k) { return extend(at2(from, k), at2(to, k), s.extend_left, s.extend_right); };
			var midL = mk(0), up = mk(s.upper), dn = mk(-s.lower);
			var prims = [
				fill([up[0], up[1], midL[1], midL[0]], BLUE, s),
				fill([midL[0], midL[1], dn[1], dn[0]], '#f23645', s),
				line(midL[0], midL[1], s, { color: '#f23645', dash: 'dash' }),
				line(up[0], up[1], s, { color: BLUE }),
				line(dn[0], dn[1], s, { color: BLUE }),
				text(midL[0][0] < -1000 ? 4 : at2(from, 0)[0], at2(from, -s.lower)[1] + 14, 'R ' + fit.r.toFixed(4), GREY, 'left')
			];
			var h0 = at2(from, 0), h1 = at2(to, 0);
			return { prims: prims, handles: P[0].i <= P[1].i ? [h0, h1] : [h1, h0] };
		}
	});
	tool('flat', {
		label: 'Flat top/bottom', group: 'lines', section: 'Channels', clicks: 3,
		defaults: { fill: true }, settings: ['extend', 'fill', 'text'],
		build: function (P, s, g) {
			var base = extend(pt(P[0]), pt(P[1]), s.extend_left, s.extend_right);
			var flat = extend(at(g, P[0].i, P[2].p), at(g, P[1].i, P[2].p), s.extend_left, s.extend_right);
			return {
				prims: [fill([base[0], base[1], flat[1], flat[0]], s.color, s), line(base[0], base[1], s), line(flat[0], flat[1], s)],
				handles: [pt(P[0]), pt(P[1]), at(g, P[0].i, P[2].p), at(g, P[1].i, P[2].p)]
			};
		},
		dragHandle: function (points, k, point) {
			if (k < 2) { points[k] = point; return; }
			points[2] = point;
		}
	});
	tool('disjoint', {
		label: 'Disjoint channel', group: 'lines', section: 'Channels', clicks: 3,
		defaults: { fill: true }, settings: ['extend', 'fill', 'text'],
		build: function (P, s, g) {
			// The second line starts at the third click and mirrors the first.
			var rise = P[1].p - P[0].p;
			var a2 = at(g, P[0].i, P[2].p), b2 = at(g, P[1].i, P[2].p - rise);
			var one = extend(pt(P[0]), pt(P[1]), s.extend_left, s.extend_right);
			var two = extend(a2, b2, s.extend_left, s.extend_right);
			return {
				prims: [fill([one[0], one[1], two[1], two[0]], s.color, s), line(one[0], one[1], s), line(two[0], two[1], s)],
				handles: [pt(P[0]), pt(P[1]), a2, b2]
			};
		},
		dragHandle: function (points, k, point) {
			if (k < 2) { points[k] = point; return; }
			if (k === 2) { points[2] = point; return; }
			// The far end of the second line sets how far it sits from the first.
			points[2] = { t: points[2].t, p: point.p + (points[1].p - points[0].p) };
		}
	});

	// ---- Pitchforks -------------------------------------------------------

	[['pitchfork', 'Pitchfork'], ['schiff', 'Schiff pitchfork'], ['mschiff', 'Modified Schiff pitchfork'], ['ipitchfork', 'Inside pitchfork']]
		.forEach(function (spec) {
			tool(spec[0], {
				label: spec[1], group: 'lines', section: 'Pitchforks', clicks: 3,
				defaults: { fill: true, levels: levels(PITCHFORK) }, settings: ['levels', 'fill'],
				build: buildPitchfork(spec[0])
			});
		});

	// ---- Fibonacci ---------------------------------------------------------

	tool('fib', {
		label: 'Fib retracement', group: 'fib', section: 'Fibonacci', shortcut: 'Alt+F',
		defaults: { color: GREY, fill: true, levels: levels(FIB) }, settings: ['levels', 'extend', 'reverse', 'labels', 'prices', 'fill'],
		build: function (P, s, g) {
			var from = s.reverse ? P[1].p : P[0].p, to = s.reverse ? P[0].p : P[1].p;
			// Level 0 sits on the second click, level 1 on the first.
			var prims = horizontalLevels(s.levels, function (v) { return to + (from - to) * v; }, P[0].x, P[1].x, s, g);
			prims.push(dashed(pt(P[0]), pt(P[1])));
			return { prims: prims };
		}
	});
	tool('fibext', {
		label: 'Trend-based fib extension', group: 'fib', section: 'Fibonacci', clicks: 3,
		defaults: { color: GREY, fill: true, levels: levels(FIB) }, settings: ['levels', 'extend', 'reverse', 'labels', 'prices', 'fill'],
		build: function (P, s, g) {
			var move = (P[1].p - P[0].p) * (s.reverse ? -1 : 1);
			var width = Math.max(Math.abs(P[1].x - P[0].x), 40);
			var prims = horizontalLevels(s.levels, function (v) { return P[2].p + move * v; }, P[2].x, P[2].x + width, s, g);
			prims.push(dashed(pt(P[0]), pt(P[1])), dashed(pt(P[1]), pt(P[2])));
			return { prims: prims };
		}
	});
	tool('fibchannel', {
		label: 'Fib channel', group: 'fib', section: 'Fibonacci', clicks: 3,
		defaults: { color: GREY, fill: true, levels: levels(FIB) }, settings: ['levels', 'extend', 'labels', 'fill'],
		build: function (P, s, g) {
			var d = P[2].p - priceOn(P[0], P[1], P[2].i);
			return { prims: parallelLevels(s.levels, P[0], P[1], function (v) { return d * v; }, s, g) };
		}
	});
	tool('fibtime', {
		label: 'Fib time zone', group: 'fib', section: 'Fibonacci',
		defaults: { levels: levels(FIB_TIMEZONE) }, settings: ['levels', 'labels'],
		build: function (P, s, g) {
			var unit = P[1].i - P[0].i;
			var prims = verticalLevels(s.levels, function (v) { return P[0].i + unit * v; }, s, g);
			prims.push(dashed(pt(P[0]), pt(P[1])));
			return { prims: prims };
		}
	});
	tool('fibfan', {
		label: 'Fib speed resistance fan', group: 'fib', section: 'Fibonacci',
		defaults: { color: GREY, fill: true, grid: true, levels: levels(SPEED), tlevels: levels(SPEED) },
		settings: ['levels', 'tlevels', 'grid', 'labels', 'reverse', 'fill'],
		build: function (P, s, g) {
			var a = pt(P[0]), b = pt(P[1]);
			if (s.reverse) { a = [P[0].x, P[1].y]; b = [P[1].x, P[0].y]; }
			var dx = b[0] - a[0], dy = b[1] - a[1];
			var prims = [];
			var priceRays = shown(s.levels).map(function (l) { return { l: l, to: [b[0], a[1] + dy * l.v] }; });
			var timeRays = shown(s.tlevels).map(function (l) { return { l: l, to: [a[0] + dx * l.v, b[1]] }; });
			priceRays.forEach(function (r, n) {
				if (n > 0) { prims.push(fill([a, ray(a, priceRays[n - 1].to), ray(a, r.to)], r.l.c, s)); }
			});
			if (s.grid !== false) {
				priceRays.forEach(function (r) { prims.push(line([a[0], r.to[1]], [b[0], r.to[1]], s, { color: r.l.c, nohit: true })); });
				timeRays.forEach(function (r) { prims.push(line([r.to[0], a[1]], [r.to[0], b[1]], s, { color: r.l.c, nohit: true })); });
			}
			priceRays.concat(timeRays).forEach(function (r) {
				if (r.to[0] === a[0] && r.to[1] === a[1]) { return; }
				prims.push(line(a, ray(a, r.to), s, { color: r.l.c }));
			});
			if (s.labels !== false) {
				priceRays.forEach(function (r) { prims.push(text(a[0] - 4, r.to[1], levelText(r.l.v), r.l.c, 'right', 'middle')); });
				timeRays.forEach(function (r) { prims.push(text(r.to[0], a[1] + (dy < 0 ? 12 : -4), levelText(r.l.v), r.l.c, 'center')); });
			}
			return { prims: prims };
		}
	});
	tool('fibtrendtime', {
		label: 'Trend-based fib time', group: 'fib', section: 'Fibonacci', clicks: 3,
		defaults: { levels: levels(FIB_TREND_TIME) }, settings: ['levels', 'labels'],
		build: function (P, s, g) {
			var unit = P[1].i - P[0].i;
			var prims = verticalLevels(s.levels, function (v) { return P[2].i + unit * v; }, s, g);
			prims.push(dashed(pt(P[0]), pt(P[1])), dashed(pt(P[1]), pt(P[2])));
			return { prims: prims };
		}
	});
	tool('fibcircles', {
		label: 'Fib circles', group: 'fib', section: 'Fibonacci',
		defaults: { fill: true, levels: levels(FIB_ROUND) }, settings: ['levels', 'labels', 'fill'],
		build: function (P, s, g) {
			// The two clicks span the level-1 circle's diameter.
			var c = mid(pt(P[0]), pt(P[1]));
			var r1 = Math.sqrt(Math.pow(P[1].x - P[0].x, 2) + Math.pow(P[1].y - P[0].y, 2)) / 2;
			var prims = [];
			shown(s.levels).forEach(function (l) {
				var r = r1 * l.v;
				prims.push({ k: 'ellipse', cx: c[0], cy: c[1], rx: r, ry: r, a0: 0, a1: Math.PI * 2, color: l.c, width: s.width, fillAlpha: s.fill === false ? 0 : 0.04 });
				if (s.labels !== false) { prims.push(text(c[0], c[1] - r - 2, levelText(l.v), l.c, 'center')); }
			});
			prims.push(dashed(pt(P[0]), pt(P[1])));
			return { prims: prims };
		}
	});
	tool('fibspiral', {
		label: 'Fib spiral', group: 'fib', section: 'Fibonacci', settings: ['reverse'],
		defaults: { color: '#f23645' },
		build: function (P, s, g) {
			// A golden spiral round the first click, through the second: the radius
			// grows by the golden ratio every quarter turn.
			var c = pt(P[0]);
			var dx = P[1].x - c[0], dy = P[1].y - c[1];
			var r0 = Math.sqrt(dx * dx + dy * dy) || 1;
			var start = Math.atan2(dy, dx);
			var turn = s.reverse ? -1 : 1;
			var pts = [];
			for (var th = -6 * Math.PI; th <= 4 * Math.PI; th += Math.PI / 48) {
				var r = r0 * Math.pow(PHI, th / (Math.PI / 2));
				if (r > 20000) { break; }
				pts.push([c[0] + r * Math.cos(start - turn * th), c[1] + r * Math.sin(start - turn * th)]);
			}
			return { prims: [{ k: 'path', pts: pts, color: s.color, width: s.width, dash: s.dash }, line(c, ray(c, pt(P[1])), s)] };
		}
	});
	tool('fibarcs', {
		label: 'Fib speed resistance arcs', group: 'fib', section: 'Fibonacci',
		defaults: { fill: true, levels: levels(FIB_ROUND) }, settings: ['levels', 'labels', 'fill', 'full'],
		build: function (P, s, g) {
			// Arcs round the first click, the level-1 arc through the second,
			// opening the way the move went.
			var c = pt(P[0]);
			var r1 = Math.sqrt(Math.pow(P[1].x - c[0], 2) + Math.pow(P[1].y - c[1], 2));
			var up = P[1].y <= c[1];
			var a0 = s.full ? 0 : (up ? Math.PI : 0), a1 = s.full ? Math.PI * 2 : (up ? Math.PI * 2 : Math.PI);
			var prims = [];
			shown(s.levels).forEach(function (l) {
				var r = r1 * l.v;
				prims.push({ k: 'ellipse', cx: c[0], cy: c[1], rx: r, ry: r, a0: a0, a1: a1, color: l.c, width: s.width, fillAlpha: s.fill === false ? 0 : 0.04 });
				if (s.labels !== false) { prims.push(text(c[0], c[1] + (up ? -r - 2 : r + 12), levelText(l.v), l.c, 'center')); }
			});
			prims.push(dashed(c, pt(P[1])));
			return { prims: prims };
		}
	});
	tool('fibwedge', {
		label: 'Fib wedge', group: 'fib', section: 'Fibonacci', clicks: 3,
		defaults: { fill: true, levels: levels(WEDGE) }, settings: ['levels', 'labels', 'fill'],
		build: function (P, s, g) {
			var c = pt(P[0]);
			var r1 = Math.sqrt(Math.pow(P[1].x - c[0], 2) + Math.pow(P[1].y - c[1], 2));
			var aB = Math.atan2(P[1].y - c[1], P[1].x - c[0]);
			var aC = Math.atan2(P[2].y - c[1], P[2].x - c[0]);
			var sweep = aC - aB;
			while (sweep > Math.PI) { sweep -= 2 * Math.PI; }
			while (sweep < -Math.PI) { sweep += 2 * Math.PI; }
			var a0 = sweep >= 0 ? aB : aB + sweep, a1 = sweep >= 0 ? aB + sweep : aB;
			var lv = shown(s.levels);
			var maxR = r1 * (lv.length ? lv[lv.length - 1].v : 1);
			var prims = [];
			lv.forEach(function (l, n) {
				var r = r1 * l.v;
				var rPrev = n > 0 ? r1 * lv[n - 1].v : 0;
				prims.push({ k: 'sector', cx: c[0], cy: c[1], r0: rPrev, r1: r, a0: a0, a1: a1, color: l.c, alpha: s.fill === false ? 0 : 0.12 });
				prims.push({ k: 'ellipse', cx: c[0], cy: c[1], rx: r, ry: r, a0: a0, a1: a1, color: l.c, width: s.width });
				if (s.labels !== false) { prims.push(text(c[0] + r * Math.cos(a1) + 3, c[1] + r * Math.sin(a1), levelText(l.v), l.c, 'left', 'middle')); }
			});
			prims.push(line(c, [c[0] + maxR * Math.cos(aB), c[1] + maxR * Math.sin(aB)], s, { color: GREY }));
			prims.push(line(c, [c[0] + maxR * Math.cos(aB + sweep), c[1] + maxR * Math.sin(aB + sweep)], s, { color: GREY }));
			return { prims: prims };
		}
	});
	tool('pitchfan', {
		label: 'Pitchfan', group: 'fib', section: 'Fibonacci', clicks: 3,
		defaults: { fill: true, levels: levels(PITCHFAN) }, settings: ['levels', 'fill'],
		build: function (P, s, g) {
			// Rays from the first click through points on the line joining the
			// other two: its middle, and each ratio of the way out to either end.
			var o = pt(P[0]);
			var m = mid(pt(P[1]), pt(P[2]));
			var along = function (v, end) { return [m[0] + (end.x - m[0]) * v, m[1] + (end.y - m[1]) * v]; };
			var prims = [];
			var lv = shown(s.levels);
			var prevUp = m, prevDown = m;
			lv.forEach(function (l) {
				var up = along(l.v, P[1]), down = along(l.v, P[2]);
				prims.push(fill([o, ray(o, prevUp), ray(o, up)], l.c, s));
				prims.push(fill([o, ray(o, prevDown), ray(o, down)], l.c, s));
				prevUp = up;
				prevDown = down;
			});
			prims.push(line(o, ray(o, m), s));
			lv.forEach(function (l) {
				prims.push(line(o, ray(o, along(l.v, P[1])), s, { color: l.c }));
				prims.push(line(o, ray(o, along(l.v, P[2])), s, { color: l.c }));
			});
			prims.push(line(pt(P[1]), pt(P[2]), s));
			return { prims: prims };
		}
	});

	// ---- Gann --------------------------------------------------------------

	tool('gannbox', {
		label: 'Gann box', group: 'fib', section: 'Gann',
		defaults: { color: GREY, fill: true, levels: levels(GANN_BOX), tlevels: levels(GANN_BOX) },
		settings: ['levels', 'tlevels', 'labels', 'reverse', 'fill'],
		build: function (P, s, g) {
			var a = pt(P[0]), b = pt(P[1]);
			var prims = [];
			var pl = shown(s.levels), tl = shown(s.tlevels);
			var yOf = function (v) { return s.reverse ? b[1] + (a[1] - b[1]) * v : a[1] + (b[1] - a[1]) * v; };
			var xOf = function (v) { return s.reverse ? b[0] + (a[0] - b[0]) * v : a[0] + (b[0] - a[0]) * v; };
			pl.forEach(function (l, n) {
				if (n > 0) { prims.push(fill([[a[0], yOf(pl[n - 1].v)], [b[0], yOf(pl[n - 1].v)], [b[0], yOf(l.v)], [a[0], yOf(l.v)]], l.c, s)); }
			});
			pl.forEach(function (l) {
				prims.push(line([a[0], yOf(l.v)], [b[0], yOf(l.v)], s, { color: l.c }));
				if (s.labels !== false) {
					prims.push(text(Math.min(a[0], b[0]) - 4, yOf(l.v), levelText(l.v), l.c, 'right', 'middle'));
					prims.push(text(Math.max(a[0], b[0]) + 4, yOf(l.v), levelText(l.v), l.c, 'left', 'middle'));
				}
			});
			tl.forEach(function (l) {
				prims.push(line([xOf(l.v), a[1]], [xOf(l.v), b[1]], s, { color: l.c }));
				if (s.labels !== false) {
					prims.push(text(xOf(l.v), Math.min(a[1], b[1]) - 4, levelText(l.v), l.c, 'center'));
					prims.push(text(xOf(l.v), Math.max(a[1], b[1]) + 12, levelText(l.v), l.c, 'center'));
				}
			});
			return { prims: prims, handles: [a, b, [a[0], b[1]], [b[0], a[1]]] };
		},
		dragHandle: function (points, k, point) {
			if (k < 2) { points[k] = point; return; }
			// The other two corners each move one coordinate of each anchor.
			if (k === 2) { points[0] = { t: point.t, p: points[0].p }; points[1] = { t: points[1].t, p: point.p }; return; }
			points[1] = { t: point.t, p: points[1].p };
			points[0] = { t: points[0].t, p: point.p };
		}
	});
	tool('gannfixed', {
		label: 'Gann square fixed', group: 'fib', section: 'Gann',
		defaults: { color: GREY, levels: levels(GANN_SQUARE), tlevels: levels(GANN_FAN) },
		settings: ['levels', 'tlevels', 'grid', 'fans', 'arcs', 'labels'],
		build: function (P, s, g) { return { prims: gannSquare(P, s, g, pt(P[0]), pt(P[1])) }; },
		// The square keeps the price-per-bar it was drawn with; only its size and corner move.
		constrain: function (points, s, chart) {
			if (!(s.ratio > 0)) { s.ratio = chart.ppb(); }
			var a = points[0], b = points[1];
			var bars = chart.indexOfTime(b.t) - chart.indexOfTime(a.t);
			var sign = b.p >= a.p ? 1 : -1;
			points[1] = { t: b.t, p: a.p + sign * Math.abs(bars) * s.ratio };
		}
	});
	tool('gannsquare', {
		label: 'Gann square', group: 'fib', section: 'Gann',
		defaults: { color: GREY, levels: levels(GANN_SQUARE), tlevels: levels(GANN_FAN) },
		settings: ['levels', 'tlevels', 'grid', 'fans', 'arcs', 'labels'],
		build: function (P, s, g) { return { prims: gannSquare(P, s, g, pt(P[0]), pt(P[1])) }; }
	});
	tool('gannfan', {
		label: 'Gann fan', group: 'fib', section: 'Gann',
		defaults: { fill: true, levels: levels(GANN_FAN) }, settings: ['levels', 'labels', 'fill'],
		build: function (P, s, g) {
			// The 1x1 line runs through the second click; the others are steeper or
			// shallower by their ratio.
			var a = pt(P[0]);
			var dx = P[1].x - a[0], dy = P[1].y - a[1];
			var lv = shown(s.levels);
			var through = function (v) { return [a[0] + dx, a[1] + dy * v]; };
			var prims = [];
			lv.forEach(function (l, n) {
				if (n > 0) { prims.push(fill([a, ray(a, through(lv[n - 1].v)), ray(a, through(l.v))], l.c, s)); }
			});
			lv.forEach(function (l) {
				prims.push(line(a, ray(a, through(l.v)), s, { color: l.c }));
				if (s.labels !== false) {
					var end = v1(a, through(l.v), Math.sqrt(dx * dx + dy * dy) * 1.2);
					prims.push(text(end[0] + 3, end[1], ratioText(l.v), l.c, 'left', 'middle'));
				}
			});
			return { prims: prims };
		}
	});

	// ---- Patterns --------------------------------------------------------

	/** Is anchor k a high (above its neighbours on average) rather than a low? */
	function isHigh(P, k) {
		var before = P[k - 1], after = P[k + 1];
		var ref = before && after ? (before.p + after.p) / 2 : (before || after || P[k]).p;
		return P[k].p >= ref;
	}

	/** Each anchor's name, above it when it is a high and below when a low. */
	function pointLabels(P, names, color) {
		var prims = [];
		names.forEach(function (name, k) {
			if (!name || !P[k]) { return; }
			var high = isHigh(P, k);
			prims.push(text(P[k].x, high ? P[k].y - 6 : P[k].y + 6, name, color, 'center', high ? 'bottom' : 'top'));
		});
		return prims;
	}

	/** A dashed line between two anchors, with a ratio written at its middle. */
	function ratioLine(a, b, ratio, color) {
		var m = mid(pt(a), pt(b));
		return [
			{ k: 'line', a: pt(a), b: pt(b), color: color, width: 1, dash: 'dash', nohit: true },
			{ k: 'box', x: m[0], y: m[1], anchor: 'middle', center: true, bg: color, fg: '#ffffff', lines: [ratioValue(ratio)], nohit: true }
		];
	}

	function ratioValue(v) { return isFinite(v) ? String(Math.round(v * 1000) / 1000) : '—'; }

	/** How far leg c-d went, as a share of leg a-b (prices only). */
	function legRatio(a, b, c, d) {
		var base = Math.abs(b.p - a.p);
		return base ? Math.abs(d.p - c.p) / base : NaN;
	}

	function zigzag(P, s) {
		return { k: 'path', pts: P.map(pt), color: s.color, width: s.width, dash: s.dash };
	}

	/**
	 * The ratios each harmonic pattern measures, as [from, to, ratio] on its
	 * anchors (X A B C D = 0..4, A B C D = 0..3).
	 */
	var HARMONIC_RATIOS = {
		xabcd: function (P) {
			return [[0, 2, legRatio(P[0], P[1], P[1], P[2])], [1, 3, legRatio(P[1], P[2], P[2], P[3])],
				[2, 4, legRatio(P[2], P[3], P[3], P[4])], [0, 4, legRatio(P[0], P[1], P[1], P[4])]];
		},
		cypher: function (P) {
			return [[0, 2, legRatio(P[0], P[1], P[1], P[2])], [0, 3, legRatio(P[0], P[1], P[0], P[3])],
				[0, 4, legRatio(P[0], P[3], P[3], P[4])]];
		},
		abcd: function (P) {
			return [[0, 2, legRatio(P[0], P[1], P[1], P[2])], [1, 3, legRatio(P[1], P[2], P[2], P[3])]];
		},
		// The lead-in, then drive 1 (anchors 1-2), A, drive 2, C, drive 3 (6).
		threedrives: function (P) {
			return [[1, 3, legRatio(P[1], P[2], P[2], P[3])], [2, 4, legRatio(P[2], P[3], P[3], P[4])],
				[3, 5, legRatio(P[3], P[4], P[4], P[5])], [4, 6, legRatio(P[4], P[5], P[5], P[6])]];
		}
	};

	function buildHarmonic(kind, names, fills) {
		return function (P, s, g) {
			var prims = fills.map(function (f) { return fill(f.map(function (k) { return pt(P[k]); }), s.color, s); });
			prims.push(zigzag(P, s));
			HARMONIC_RATIOS[kind](P).forEach(function (r) {
				prims = prims.concat(ratioLine(P[r[0]], P[r[1]], r[2], s.color));
			});
			return { prims: prims.concat(pointLabels(P, names, s.color)) };
		};
	}

	var PATTERN_FILL = { fill: true };

	tool('xabcd', {
		label: 'XABCD pattern', group: 'patterns', section: 'Chart patterns', clicks: 5, defaults: PATTERN_FILL, settings: ['fill'],
		build: buildHarmonic('xabcd', ['X', 'A', 'B', 'C', 'D'], [[0, 1, 2], [2, 3, 4]])
	});
	tool('cypher', {
		label: 'Cypher pattern', group: 'patterns', section: 'Chart patterns', clicks: 5, defaults: PATTERN_FILL, settings: ['fill'],
		build: buildHarmonic('cypher', ['X', 'A', 'B', 'C', 'D'], [[0, 1, 2], [2, 3, 4]])
	});
	tool('headshoulders', {
		label: 'Head and shoulders', group: 'patterns', section: 'Chart patterns', clicks: 7, defaults: PATTERN_FILL, settings: ['fill'],
		build: function (P, s, g) {
			// The neckline runs through the two troughs either side of the head,
			// out to the pattern's first and last anchors.
			var neck = [at(g, P[0].i, priceOn(P[2], P[4], P[0].i)), at(g, P[6].i, priceOn(P[2], P[4], P[6].i))];
			var prims = [[0, 1, 2], [2, 3, 4], [4, 5, 6]].map(function (f) { return fill(f.map(function (k) { return pt(P[k]); }), s.color, s); });
			prims.push(zigzag(P, s));
			prims.push(line(neck[0], neck[1], s, { nohit: true }));
			return { prims: prims.concat(pointLabels(P, [null, 'Left Shoulder', null, 'Head', null, 'Right Shoulder'], s.color)) };
		}
	});
	tool('abcd', {
		label: 'ABCD pattern', group: 'patterns', section: 'Chart patterns', clicks: 4,
		build: buildHarmonic('abcd', ['A', 'B', 'C', 'D'], [])
	});
	tool('trianglepattern', {
		label: 'Triangle pattern', group: 'patterns', section: 'Chart patterns', clicks: 4, defaults: PATTERN_FILL, settings: ['fill'],
		build: function (P, s, g) {
			// The upper and lower sides through A-C and B-D, out to where they
			// meet when that is ahead of D, else as far as the later of C and D.
			var end = trianglePoint(P);
			var ac = [pt(P[0]), at(g, end, priceOn(P[0], P[2], end))];
			var bd = [pt(P[1]), at(g, end, priceOn(P[1], P[3], end))];
			var prims = [fill([ac[0], ac[1], bd[1], bd[0]], s.color, s), zigzag(P, s),
				line(ac[0], ac[1], s, { nohit: true }), line(bd[0], bd[1], s, { nohit: true })];
			return { prims: prims.concat(pointLabels(P, ['A', 'B', 'C', 'D'], s.color)) };
		}
	});

	/** The bar position a triangle's sides run to: where A-C and B-D cross, when that comes after the last anchor and within three times the pattern's width. */
	function trianglePoint(P) {
		var last = Math.max(P[2].i, P[3].i);
		var first = Math.min(P[0].i, P[1].i);
		var s1 = P[2].i !== P[0].i ? (P[2].p - P[0].p) / (P[2].i - P[0].i) : NaN;
		var s2 = P[3].i !== P[1].i ? (P[3].p - P[1].p) / (P[3].i - P[1].i) : NaN;
		if (!isFinite(s1) || !isFinite(s2) || s1 === s2) { return last; }
		var i = (P[1].p - P[0].p + s1 * P[0].i - s2 * P[1].i) / (s1 - s2);
		return i > last && i - first <= 3 * (last - first) ? i : last;
	}

	tool('threedrives', {
		label: 'Three drives pattern', group: 'patterns', section: 'Chart patterns', clicks: 7,
		build: buildHarmonic('threedrives', [null, null, '1', 'A', '2', 'C', '3'], [])
	});

	// ---- Elliott waves -------------------------------------------------------

	var ROMAN = ['I', 'II', 'III', 'IV', 'V'];
	var CIRCLED = { 1: '①', 2: '②', 3: '③', 4: '④', 5: '⑤', A: 'Ⓐ', B: 'Ⓑ', C: 'Ⓒ', D: 'Ⓓ', E: 'Ⓔ', W: 'Ⓦ', X: 'Ⓧ', Y: 'Ⓨ', Z: 'Ⓩ' };

	/** How a wave label is written at each degree, largest first. */
	var DEGREES = [
		{ v: 'cycle', label: 'Cycle', f: function (n) { return typeof n === 'number' ? ROMAN[n - 1] : n; } },
		{ v: 'primary', label: 'Primary', f: function (n) { return CIRCLED[n]; } },
		{ v: 'intermediate', label: 'Intermediate', f: function (n) { return '(' + n + ')'; } },
		{ v: 'minor', label: 'Minor', f: function (n) { return String(n); } },
		{ v: 'minute', label: 'Minute', f: function (n) { return '(' + (typeof n === 'number' ? ROMAN[n - 1] : n).toLowerCase() + ')'; } },
		{ v: 'minuette', label: 'Minuette', f: function (n) { return (typeof n === 'number' ? ROMAN[n - 1] : n).toLowerCase(); } }
	];

	function waveLabel(degree, n) {
		var d = DEGREES.filter(function (x) { return x.v === degree; })[0] || DEGREES[2];
		return d.f(n);
	}

	var DEGREE_SETTING = { pick: 'degree', label: 'Degree', options: DEGREES.map(function (d) { return [d.v, d.label]; }) };

	function elliott(key, label, names) {
		tool(key, {
			label: label, group: 'patterns', section: 'Elliott waves', clicks: names.length + 1,
			defaults: { degree: 'intermediate' }, settings: [DEGREE_SETTING],
			build: function (P, s) {
				// The first anchor is where the wave starts and carries no label.
				var labels = [null].concat(names.map(function (n) { return waveLabel(s.degree, n); }));
				return { prims: [zigzag(P, s)].concat(pointLabels(P, labels, s.color)) };
			}
		});
	}
	elliott('elliottimpulse', 'Elliott impulse wave (1·2·3·4·5)', [1, 2, 3, 4, 5]);
	elliott('elliottcorrect', 'Elliott correction wave (A·B·C)', ['A', 'B', 'C']);
	elliott('elliotttriangle', 'Elliott triangle wave (A·B·C·D·E)', ['A', 'B', 'C', 'D', 'E']);
	elliott('elliottdouble', 'Elliott double combo wave (W·X·Y)', ['W', 'X', 'Y']);
	elliott('elliotttriple', 'Elliott triple combo wave (W·X·Y·X·Z)', ['W', 'X', 'Y', 'X', 'Z']);

	// ---- Cycles --------------------------------------------------------------

	/** The bar position at screen x. */
	function indexAt(g, x) {
		var step = g.x(1) - g.x(0);
		return step ? (x - g.x(0)) / step : 0;
	}

	/** Bar positions start + k * step for whole k, across the visible plot (k >= 0 only when `forward`). */
	function repeats(g, start, step, forward) {
		step = Math.abs(step);
		if (!(step > 0)) { return [start]; }
		var lo = indexAt(g, 0), hi = indexAt(g, g.w);
		var k0 = forward ? 0 : Math.ceil((lo - start) / step) - 1;
		var k1 = Math.floor((hi - start) / step) + 1;
		var out = [];
		for (var k = k0; k <= k1 && out.length < 2000; k++) { out.push(start + k * step); }
		return out;
	}

	tool('cycliclines', {
		label: 'Cyclic lines', group: 'patterns', section: 'Cycles',
		build: function (P, s, g) {
			// A line at the first click, then one every interval to the right.
			var prims = repeats(g, P[0].i, P[1].i - P[0].i, true).map(function (i) {
				return line([g.x(i), 0], [g.x(i), g.h], s);
			});
			prims.push(dashed(pt(P[0]), pt(P[1])));
			return { prims: prims };
		}
	});
	tool('timecycles', {
		label: 'Time cycles', group: 'patterns', section: 'Cycles', defaults: PATTERN_FILL, settings: ['fill'],
		build: function (P, s, g) {
			// Half circles between the clicks, standing on the first click's
			// price, repeated both ways; the second click's price sets their height.
			var d = Math.abs(P[1].i - P[0].i);
			var rx = Math.abs(P[1].x - P[0].x) / 2;
			var ry = Math.abs(P[1].y - P[0].y) || rx;
			var up = P[1].y <= P[0].y;
			var a0 = up ? Math.PI : 0, a1 = up ? 2 * Math.PI : Math.PI;
			var prims = [];
			repeats(g, Math.min(P[0].i, P[1].i), d, false).forEach(function (i) {
				var cx = g.x(i + d / 2);
				var arch = [];
				for (var n = 0; n <= 24; n++) { var a = a0 + (a1 - a0) * n / 24; arch.push([cx + rx * Math.cos(a), P[0].y + ry * Math.sin(a)]); }
				prims.push({ k: 'fill', pts: arch, color: s.color, alpha: s.fill === false ? 0 : 0.1 });
				prims.push({ k: 'ellipse', cx: cx, cy: P[0].y, rx: rx, ry: ry, a0: a0, a1: a1, color: s.color, width: s.width, dash: s.dash });
			});
			prims.push(line([0, P[0].y], [g.w, P[0].y], s, { color: GREY, width: 1, nohit: true }));
			return { prims: prims };
		}
	});
	tool('sineline', {
		label: 'Sine line', group: 'patterns', section: 'Cycles',
		build: function (P, s, g) {
			// The first click is a peak (or trough), the second the next trough
			// (or peak): half a wave apart, carried across the whole plot.
			var dx = P[1].x - P[0].x;
			var midY = (P[0].y + P[1].y) / 2, amp = (P[0].y - P[1].y) / 2;
			if (!dx) { return { prims: [line(pt(P[0]), pt(P[1]), s)] }; }
			var pts = [];
			for (var x = 0; x <= g.w; x += 2) { pts.push([x, sineY(x, P[0].x, dx, midY, amp)]); }
			return { prims: [{ k: 'path', pts: pts, color: s.color, width: s.width, dash: s.dash }] };
		}
	});

	/** The sine line's height at x: a crest at x0, the next trough at x0 + dx. */
	function sineY(x, x0, dx, midY, amp) { return midY + amp * Math.cos(Math.PI * (x - x0) / dx); }

	// ---- Forecasting -------------------------------------------------------

	var GREEN_ZONE = '#089981', RED_ZONE = '#f23645';

	/** An arrow head at b, coming from a. */
	function arrowHead(a, b, color, width) {
		var ang = Math.atan2(b[1] - a[1], b[0] - a[0]);
		var l = 8;
		return {
			k: 'path', nohit: true, color: color, width: width || 1,
			pts: [[b[0] - l * Math.cos(ang - 0.45), b[1] - l * Math.sin(ang - 0.45)], b, [b[0] - l * Math.cos(ang + 0.45), b[1] - l * Math.sin(ang + 0.45)]]
		};
	}

	function signed(v, fmt) { return (v >= 0 ? '+' : '−') + fmt(Math.abs(v)); }
	function pct2(v) { return v.toFixed(2); }
	function pctOf(v, base) { return base ? v / Math.abs(base) * 100 : 0; }

	function amountText(v) {
		var a = Math.abs(v);
		return a >= 1e6 ? (v / 1e6).toFixed(2) + 'M' : a >= 1e4 ? (v / 1e3).toFixed(1) + 'K' : v.toFixed(2);
	}

	/**
	 * Where a long or short trade went over the bars after its entry, up to the
	 * box's right edge: the first bar to reach the stop or the target closes it
	 * (a bar that reaches both counts as stopped). Otherwise it is still open at
	 * the newest bar in range. Null before any bar after the entry exists.
	 */
	function tradeOutcome(bars, from, to, target, stop, long) {
		var last = Math.min(bars.length - 1, Math.floor(to));
		for (var i = Math.max(0, Math.floor(from) + 1); i <= last; i++) {
			var hi = bars[i][2], lo = bars[i][3];
			if (long ? lo <= stop : hi >= stop) { return { closed: true, i: i, price: stop }; }
			if (long ? hi >= target : lo <= target) { return { closed: true, i: i, price: target }; }
		}
		if (last > from && last >= 0) { return { closed: false, i: last, price: bars[last][4] }; }
		return null;
	}

	/** Shares a risk buys: the amount at risk over the distance to the stop, whole shares when there is at least one. */
	function positionQty(account, riskPct, entry, stop) {
		var risk = Math.abs(entry - stop);
		var qty = risk > 0 ? (account * riskPct / 100) / risk : 0;
		return qty >= 1 ? Math.floor(qty) : Math.round(qty * 1000) / 1000;
	}

	function buildPosition(long) {
		return function (P, s, g) {
			var entry = P[0], tgt = P[1], stp = P[2];
			var x0 = entry.x, x1 = tgt.x;
			var xl = Math.min(x0, x1), xr = Math.max(x0, x1);
			var ye = entry.y, yt = tgt.y, ys = stp.y;
			var fmt = g.fmt;
			var qty = positionQty(s.account, s.risk, entry.p, stp.p);
			var prims = [
				{ k: 'fill', pts: [[xl, ye], [xr, ye], [xr, yt], [xl, yt]], color: GREEN_ZONE, alpha: 0.2 },
				{ k: 'fill', pts: [[xl, ye], [xr, ye], [xr, ys], [xl, ys]], color: RED_ZONE, alpha: 0.2 },
				line([xl, ye], [xr, ye], s, { color: GREY }),
				line([xl, yt], [xr, yt], s, { color: GREEN_ZONE, nohit: true }),
				line([xl, ys], [xr, ys], s, { color: RED_ZONE, nohit: true })
			];
			var outcome = tradeOutcome(g.bars, entry.i, tgt.i, tgt.p, stp.p, long);
			var pnlLine = 'Qty: ' + qty;
			var ahead = null;
			if (outcome) {
				var exit = [g.x(outcome.i), g.y(outcome.price)];
				ahead = long ? outcome.price >= entry.p : outcome.price <= entry.p;
				prims.push({ k: 'fill', pts: [[xl, ye], [exit[0], ye], [exit[0], exit[1]], [xl, exit[1]]], color: ahead ? GREEN_ZONE : RED_ZONE, alpha: 0.25 });
				prims.push({ k: 'line', a: [x0, ye], b: exit, color: GREY, width: 1, dash: 'dash', nohit: true });
				var pnl = (outcome.price - entry.p) * (long ? 1 : -1) * qty;
				pnlLine = (outcome.closed ? 'Closed P&L: ' : 'Open P&L: ') + amountText(pnl) + ', Qty: ' + qty;
			}
			var dT = tgt.p - entry.p, dS = stp.p - entry.p;
			var risk = Math.abs(dS);
			var rr = risk > 0 ? Math.abs(dT) / risk : 0;
			var cx = (xl + xr) / 2;
			var top = Math.min(yt, ys), bottom = Math.max(yt, ys);
			var tgtAbove = yt <= ys;
			var tgtText = 'Target: ' + fmt(tgt.p) + ' (' + signed(dT, fmt) + ', ' + signed(pctOf(dT, entry.p), pct2) + '%), Amount: ' + amountText(Math.abs(dT) * qty);
			var stpText = 'Stop: ' + fmt(stp.p) + ' (' + signed(dS, fmt) + ', ' + signed(pctOf(dS, entry.p), pct2) + '%), Amount: ' + amountText(Math.abs(dS) * qty);
			prims.push({ k: 'box', x: cx, y: tgtAbove ? top - 4 : bottom + 4, anchor: tgtAbove ? 'bottom' : 'top', center: true, bg: GREEN_ZONE, fg: '#ffffff', lines: [tgtText], nohit: true });
			prims.push({ k: 'box', x: cx, y: tgtAbove ? bottom + 4 : top - 4, anchor: tgtAbove ? 'top' : 'bottom', center: true, bg: RED_ZONE, fg: '#ffffff', lines: [stpText], nohit: true });
			prims.push({ k: 'box', x: cx, y: ye, anchor: 'middle', center: true, bg: ahead === false ? RED_ZONE : ahead ? GREEN_ZONE : GREY, fg: '#ffffff', lines: [pnlLine, 'Risk/Reward Ratio: ' + rr.toFixed(2)], nohit: true });
			return { prims: prims, handles: [[x0, ye], [x0, yt], [x0, ys], [x1, ye]] };
		};
	}

	/** One click: the entry. The target and stop start a set share of the visible prices away, the box a set width. */
	function expandPosition(long) {
		return function (points, s, h) {
			var e = points[0];
			var step = h.priceSpan() * 0.15;
			var end = h.timeOfIndex(h.indexOfTime(e.t) + Math.max(10, Math.round(160 / h.barW())));
			return [e, { t: end, p: e.p + (long ? step : -step) }, { t: end, p: e.p - (long ? step : -step) }];
		};
	}

	/** Handles: the entry, the target and stop (price only), the right edge (time only). */
	function dragPosition(points, k, point) {
		if (k === 0) { points[0] = point; return; }
		if (k === 1) { points[1] = { t: points[1].t, p: point.p }; return; }
		if (k === 2) { points[2] = { t: points[2].t, p: point.p }; return; }
		points[1] = { t: point.t, p: points[1].p };
		points[2] = { t: point.t, p: points[2].p };
	}

	var POSITION_SETTINGS = [{ num: 'account', label: 'Account size', min: 0 }, { num: 'risk', label: 'Risk (% of account)', min: 0, max: 100 }];

	tool('long', {
		label: 'Long position', group: 'forecast', section: 'Forecasting', clicks: 1, anchors: 3,
		defaults: { account: 1000, risk: 25 }, settings: POSITION_SETTINGS,
		build: buildPosition(true), expand: expandPosition(true), dragHandle: dragPosition
	});
	tool('short', {
		label: 'Short position', group: 'forecast', section: 'Forecasting', clicks: 1, anchors: 3,
		defaults: { account: 1000, risk: 25 }, settings: POSITION_SETTINGS,
		build: buildPosition(false), expand: expandPosition(false), dragHandle: dragPosition
	});
	tool('forecast', {
		label: 'Position forecast', group: 'forecast', section: 'Forecasting',
		build: function (P, s, g) {
			// From the first click to the second. Once the bars pass the second
			// click's time: did the price reach the target on the way?
			var a = pt(P[0]), b = pt(P[1]);
			var d = P[1].p - P[0].p;
			var up = d >= 0;
			var state = forecastState(g.bars, P[0].i, P[1].i, P[1].p, up);
			var color = state === 'Success' ? GREEN_ZONE : state === 'Failure' ? RED_ZONE : s.color;
			var bars = Math.round(P[1].i - P[0].i);
			return {
				prims: [
					line(a, b, s, { color: color, dash: 'dash' }),
					arrowHead(a, b, color, s.width),
					{ k: 'box', x: b[0], y: up ? b[1] - 8 : b[1] + 8, anchor: up ? 'bottom' : 'top', center: true, bg: color, fg: '#ffffff', nohit: true,
						lines: [signed(d, g.fmt) + ' (' + signed(pctOf(d, P[0].p), pct2) + '%)', bars + (Math.abs(bars) === 1 ? ' bar' : ' bars') + ', ' + g.span(P[0].t, P[1].t)].concat(state ? [state] : []) }
				]
			};
		}
	});

	/** 'Success' once the price reaches the target, 'Failure' when the target's time passes without it, else null. */
	function forecastState(bars, from, to, target, up) {
		var last = Math.min(bars.length - 1, Math.floor(to));
		for (var i = Math.max(0, Math.floor(from) + 1); i <= last; i++) {
			if (up ? bars[i][2] >= target : bars[i][3] <= target) { return 'Success'; }
		}
		return bars.length - 1 >= to ? 'Failure' : null;
	}

	tool('barspattern', {
		label: 'Bars pattern', group: 'forecast', section: 'Forecasting', anchors: 3, settings: ['mirror', 'flip'],
		build: function (P, s, g) {
			// The bars between the first two clicks, copied to the third anchor:
			// its time is where the copy's first bar goes, its price that bar's open.
			var from = Math.max(0, Math.round(Math.min(P[0].i, P[1].i)));
			var to = Math.min(g.bars.length - 1, Math.round(Math.max(P[0].i, P[1].i)));
			var prims = [{ k: 'line', a: pt(P[0]), b: pt(P[1]), color: s.color, width: 1, dash: 'dash', nohit: true }];
			if (!(to >= from) || !g.bars[from]) { return { prims: prims }; }
			var copy = patternCopy(g.bars, from, to, P[2].p, s.mirror, s.flip);
			var half = Math.max(1, g.barW / 3);
			copy.forEach(function (bar, k) {
				var x = g.x(P[2].i + k);
				prims.push({ k: 'line', a: [x, g.y(bar[1])], b: [x, g.y(bar[2])], color: s.color, width: 1 });
				prims.push({ k: 'line', a: [x - half, g.y(bar[0])], b: [x, g.y(bar[0])], color: s.color, width: 1, nohit: true });
				prims.push({ k: 'line', a: [x, g.y(bar[3])], b: [x + half, g.y(bar[3])], color: s.color, width: 1, nohit: true });
			});
			return { prims: prims };
		},
		expand: function (points, s, h) {
			var i0 = h.indexOfTime(points[0].t), i1 = h.indexOfTime(points[1].t);
			var from = Math.max(0, Math.round(Math.min(i0, i1)));
			var to = Math.round(Math.max(i0, i1));
			var bar = h.bars()[from];
			return [points[0], points[1], { t: h.timeOfIndex(to + 1), p: bar ? bar[1] : points[0].p }];
		}
	});

	/**
	 * The bars from..to as [open, high, low, close], moved so the first one
	 * opens at `open`; mirrored runs them backwards in time (each bar's open and
	 * close swap), flipped turns them upside down about that first open.
	 */
	function patternCopy(bars, from, to, open, mirror, flip) {
		var n = to - from;
		var base = bars[mirror ? to : from][mirror ? 4 : 1];
		var map = function (p) { return open + (flip ? base - p : p - base); };
		var out = [];
		for (var k = 0; k <= n; k++) {
			var b = bars[from + (mirror ? n - k : k)];
			var o = map(mirror ? b[4] : b[1]), c = map(mirror ? b[1] : b[4]);
			var h = map(b[2]), l = map(b[3]);
			out.push([o, Math.max(h, l), Math.min(h, l), c]);
		}
		return out;
	}

	/**
	 * Ghost feed: made-up candles along the path the member clicks, one a bar,
	 * each opening at the last one's close and closing on the path, its wicks
	 * reaching a third of its body (or a tenth of the move per bar) past it.
	 */
	function ghostCandles(P) {
		var out = [];
		for (var k = 1; k < P.length && out.length < 2000; k++) {
			var a = P[k - 1], b = P[k];
			var from = Math.round(a.i), to = Math.round(b.i), step = to >= from ? 1 : -1;
			var prev = a.p;
			for (var i = from + step; step > 0 ? i <= to : i >= to; i += step) {
				var close = priceOn(a, b, i);
				var body = Math.abs(close - prev);
				var wick = Math.max(body / 3, Math.abs(b.p - a.p) / Math.max(1, Math.abs(to - from)) / 10);
				out.push({ i: i, o: prev, c: close, h: Math.max(prev, close) + wick, l: Math.min(prev, close) - wick });
				prev = close;
			}
		}
		return out;
	}

	tool('ghostfeed', {
		label: 'Ghost feed', group: 'forecast', section: 'Forecasting', many: 'click',
		build: function (P, s, g) {
			var half = Math.max(1, g.barW * 0.35);
			var prims = [];
			ghostCandles(P).forEach(function (c) {
				var x = g.x(c.i), color = c.c >= c.o ? GREEN_ZONE : RED_ZONE;
				var yt = g.y(Math.max(c.o, c.c)), yb = Math.max(g.y(Math.min(c.o, c.c)), yt + 1);
				prims.push({ k: 'line', a: [x, g.y(c.h)], b: [x, g.y(c.l)], color: color, width: 1 });
				prims.push({ k: 'fill', pts: [[x - half, yt], [x + half, yt], [x + half, yb], [x - half, yb]], color: color, alpha: 0.6 });
			});
			if (!prims.length) { prims.push(line(pt(P[0]), pt(P[P.length - 1]), s)); }
			return { prims: prims };
		}
	});
	tool('sector', {
		label: 'Sector', group: 'forecast', section: 'Forecasting', clicks: 3, defaults: { fill: true }, settings: ['fill'],
		build: function (P, s, g) {
			// Round the first click, out to the second; the third sets where it ends.
			var c = pt(P[0]);
			var r = Math.sqrt(Math.pow(P[1].x - c[0], 2) + Math.pow(P[1].y - c[1], 2));
			var a0 = Math.atan2(P[1].y - c[1], P[1].x - c[0]);
			var a1 = Math.atan2(P[2].y - c[1], P[2].x - c[0]);
			var sweep = a1 - a0;
			while (sweep > Math.PI) { sweep -= 2 * Math.PI; }
			while (sweep < -Math.PI) { sweep += 2 * Math.PI; }
			var lo = sweep >= 0 ? a0 : a0 + sweep, hi = sweep >= 0 ? a0 + sweep : a0;
			var end = [c[0] + r * Math.cos(a0 + sweep), c[1] + r * Math.sin(a0 + sweep)];
			return {
				prims: [
					{ k: 'sector', cx: c[0], cy: c[1], r0: 0, r1: r, a0: lo, a1: hi, color: s.color, alpha: s.fill === false ? 0 : 0.15 },
					{ k: 'ellipse', cx: c[0], cy: c[1], rx: r, ry: r, a0: lo, a1: hi, color: s.color, width: s.width, dash: s.dash },
					line(c, pt(P[1]), s), line(c, end, s)
				],
				handles: [c, pt(P[1]), end]
			};
		}
	});

	// ---- Volume-based ------------------------------------------------------

	/** The volume-weighted average of the typical price (high + low + close) / 3, from bar `from` on: [[i, value], ...]. */
	function anchoredVwap(bars, from, to) {
		var out = [];
		var pv = 0, v = 0;
		for (var i = Math.max(0, from); i <= to && i < bars.length; i++) {
			var b = bars[i];
			var vol = b[5] || 0;
			var typical = (b[2] + b[3] + b[4]) / 3;
			pv += typical * vol;
			v += vol;
			out.push([i, v > 0 ? pv / v : typical]);
		}
		return out;
	}

	/**
	 * The volume traded at each price from bar `from` to `to`, in `rows` equal
	 * rows between the lowest low and highest high. A bar's volume is spread
	 * evenly over the rows its range touches, and counts as up volume when it
	 * closed at or above its open. The point of control is the busiest row; the
	 * value area grows from it a row at a time, towards the busier neighbour,
	 * until it holds `va` percent of the volume.
	 */
	function volumeProfile(bars, from, to, rows, va) {
		from = Math.max(0, from);
		to = Math.min(bars.length - 1, to);
		if (!(to >= from) || !(rows >= 1)) { return null; }
		var lo = Infinity, hi = -Infinity, i, r;
		for (i = from; i <= to; i++) { lo = Math.min(lo, bars[i][3]); hi = Math.max(hi, bars[i][2]); }
		if (!(hi > lo)) { hi = lo + 1e-9; }
		var step = (hi - lo) / rows;
		var up = [], down = [];
		for (r = 0; r < rows; r++) { up.push(0); down.push(0); }
		for (i = from; i <= to; i++) {
			var b = bars[i];
			var r0 = Math.min(rows - 1, Math.max(0, Math.floor((b[3] - lo) / step)));
			var r1 = Math.min(rows - 1, Math.max(0, Math.floor((b[2] - lo) / step)));
			var share = (b[5] || 0) / (r1 - r0 + 1);
			for (r = r0; r <= r1; r++) {
				if (b[4] >= b[1]) { up[r] += share; } else { down[r] += share; }
			}
		}
		var total = 0, poc = 0;
		for (r = 0; r < rows; r++) {
			total += up[r] + down[r];
			if (up[r] + down[r] > up[poc] + down[poc]) { poc = r; }
		}
		var vaLo = poc, vaHi = poc, inside = up[poc] + down[poc];
		while (inside < total * va / 100 && (vaLo > 0 || vaHi < rows - 1)) {
			var below = vaLo > 0 ? up[vaLo - 1] + down[vaLo - 1] : -1;
			var above = vaHi < rows - 1 ? up[vaHi + 1] + down[vaHi + 1] : -1;
			if (above >= below) { vaHi++; inside += above; } else { vaLo--; inside += below; }
		}
		return { lo: lo, hi: hi, step: step, up: up, down: down, poc: poc, vaLo: vaLo, vaHi: vaHi, total: total };
	}

	/** A profile's rows drawn from the left edge, the longest 30% of the range's width. */
	function buildProfile(from, to, xLeft, xRight, s, g) {
		var prof = volumeProfile(g.bars, from, to, s.rows, s.va);
		if (!prof) { return []; }
		var prims = [];
		var width = (xRight - xLeft) * 0.3;
		var max = 0, r;
		for (r = 0; r < s.rows; r++) { max = Math.max(max, prof.up[r] + prof.down[r]); }
		var yHi = g.y(prof.hi), yLo = g.y(prof.lo);
		prims.push({ k: 'fill', pts: [[xLeft, yHi], [xRight, yHi], [xRight, yLo], [xLeft, yLo]], color: '#2962ff', alpha: 0.04 });
		for (r = 0; r < s.rows && max > 0; r++) {
			var y0 = g.y(prof.lo + prof.step * r), y1 = g.y(prof.lo + prof.step * (r + 1));
			var inVa = r >= prof.vaLo && r <= prof.vaHi;
			var wu = prof.up[r] / max * width, wd = prof.down[r] / max * width;
			var gap = Math.abs(y1 - y0) > 3 ? 1 : 0;
			prims.push({ k: 'fill', pts: [[xLeft, y0 - gap], [xLeft + wu, y0 - gap], [xLeft + wu, y1], [xLeft, y1]], color: '#2962ff', alpha: inVa ? 0.6 : 0.25 });
			prims.push({ k: 'fill', pts: [[xLeft + wu, y0 - gap], [xLeft + wu + wd, y0 - gap], [xLeft + wu + wd, y1], [xLeft + wu, y1]], color: '#fbc02d', alpha: inVa ? 0.6 : 0.25 });
		}
		var yPoc = g.y(prof.lo + prof.step * (prof.poc + 0.5));
		prims.push({ k: 'line', a: [xLeft, yPoc], b: [xRight, yPoc], color: '#f23645', width: 1, nohit: true });
		prims.push({ k: 'path', pts: [[xLeft, yHi], [xRight, yHi], [xRight, yLo], [xLeft, yLo]], closed: true, color: '#2962ff', width: 1, dash: 'dash' });
		return prims;
	}

	var PROFILE_SETTINGS = [{ num: 'rows', label: 'Rows', min: 5, max: 500, step: 1 }, { num: 'va', label: 'Value area (%)', min: 1, max: 100, step: 1 }];

	tool('avwap', {
		label: 'Anchored VWAP', group: 'forecast', section: 'Volume-based', clicks: 1, defaults: { width: 2 },
		build: function (P, s, g) {
			var series = anchoredVwap(g.bars, Math.max(0, Math.round(P[0].i)), g.bars.length - 1);
			if (!series.length) { return { prims: [line(pt(P[0]), [P[0].x + 1, P[0].y], s)] }; }
			var pts = series.map(function (q) { return [g.x(q[0]), g.y(q[1])]; });
			return {
				prims: [{ k: 'path', pts: pts, color: s.color, width: s.width, dash: s.dash }],
				handles: [pts[0]],
				priceTag: series[series.length - 1][1]
			};
		}
	});
	tool('fixedvp', {
		label: 'Fixed range volume profile', group: 'forecast', section: 'Volume-based',
		defaults: { rows: 24, va: 70 }, settings: PROFILE_SETTINGS,
		build: function (P, s, g) {
			var from = Math.round(Math.min(P[0].i, P[1].i)), to = Math.round(Math.max(P[0].i, P[1].i));
			var prims = buildProfile(from, to, g.x(from) - g.barW / 2, g.x(to) + g.barW / 2, s, g);
			var mid = (P[0].y + P[1].y) / 2;
			var lefFirst = P[0].i <= P[1].i;
			return {
				prims: prims.length ? prims : [line(pt(P[0]), pt(P[1]), s)],
				handles: lefFirst ? [[g.x(from), mid], [g.x(to), mid]] : [[g.x(to), mid], [g.x(from), mid]]
			};
		}
	});
	tool('anchoredvp', {
		label: 'Anchored volume profile', group: 'forecast', section: 'Volume-based', clicks: 1,
		defaults: { rows: 24, va: 70 }, settings: PROFILE_SETTINGS,
		build: function (P, s, g) {
			var from = Math.max(0, Math.round(P[0].i)), to = g.bars.length - 1;
			var prims = buildProfile(from, to, g.x(from) - g.barW / 2, g.x(to) + g.barW / 2, s, g);
			return { prims: prims.length ? prims : [line(pt(P[0]), [P[0].x + 1, P[0].y], s)], handles: [[g.x(from), P[0].y]] };
		}
	});

	// ---- Measurers -----------------------------------------------------------

	function rangeLines(P, g, price, time) {
		var out = [];
		if (price) {
			var d = P[1].p - P[0].p;
			out.push(signed(d, g.fmt) + ' (' + signed(pctOf(d, P[0].p), pct2) + '%)');
		}
		if (time) {
			var from = Math.round(Math.min(P[0].i, P[1].i)), to = Math.round(Math.max(P[0].i, P[1].i));
			var vol = 0;
			for (var i = Math.max(0, from); i <= to && i < g.bars.length; i++) { vol += g.bars[i][5] || 0; }
			var bars = Math.round(P[1].i - P[0].i);
			out.push(bars + (Math.abs(bars) === 1 ? ' bar' : ' bars') + ', ' + g.span(P[0].t, P[1].t));
			out.push('Vol ' + amountText(vol).replace(/\.00$/, ''));
		}
		return out;
	}

	function buildRange(price, time) {
		return function (P, s, g) {
			var up = price ? P[1].p >= P[0].p : P[1].i >= P[0].i;
			var color = up ? '#2962ff' : RED_ZONE;
			var xl = Math.min(P[0].x, P[1].x), xr = Math.max(P[0].x, P[1].x);
			var yt = Math.min(P[0].y, P[1].y), yb = Math.max(P[0].y, P[1].y);
			var mx = (P[0].x + P[1].x) / 2, my = (P[0].y + P[1].y) / 2;
			var prims = [{ k: 'fill', pts: [[xl, yt], [xr, yt], [xr, yb], [xl, yb]], color: color, alpha: 0.15 }];
			if (price) {
				prims.push({ k: 'line', a: [xl, P[0].y], b: [xr, P[0].y], color: color, width: 1 });
				prims.push({ k: 'line', a: [xl, P[1].y], b: [xr, P[1].y], color: color, width: 1 });
				prims.push({ k: 'line', a: [mx, P[0].y], b: [mx, P[1].y], color: color, width: 1, nohit: true });
				prims.push(arrowHead([mx, P[0].y], [mx, P[1].y], color));
			}
			if (time) {
				prims.push({ k: 'line', a: [P[0].x, yt], b: [P[0].x, yb], color: color, width: 1 });
				prims.push({ k: 'line', a: [P[1].x, yt], b: [P[1].x, yb], color: color, width: 1 });
				prims.push({ k: 'line', a: [P[0].x, my], b: [P[1].x, my], color: color, width: 1, nohit: true });
				prims.push(arrowHead([P[0].x, my], [P[1].x, my], color));
			}
			var below = price ? P[1].y >= P[0].y : true;
			prims.push({ k: 'box', x: mx, y: below ? yb + 6 : yt - 6, anchor: below ? 'top' : 'bottom', center: true, bg: color, fg: '#ffffff', nohit: true, lines: rangeLines(P, g, price, time) });
			return { prims: prims };
		};
	}

	tool('pricerange', { label: 'Price range', group: 'forecast', section: 'Measurers', build: buildRange(true, false) });
	tool('daterange', { label: 'Date range', group: 'forecast', section: 'Measurers', build: buildRange(false, true) });
	tool('datepricerange', { label: 'Date and price range', group: 'forecast', section: 'Measurers', build: buildRange(true, true) });

	/** The measure tool's box: a date and price range that is never saved. */
	var measure = buildRange(true, true);

	function v1(a, b, len) {
		var dx = b[0] - a[0], dy = b[1] - a[1];
		var l = Math.sqrt(dx * dx + dy * dy) || 1;
		return [a[0] + dx / l * len, a[1] + dy / l * len];
	}

	// ------------------------------------------------------------------
	// Brushes, arrows and shapes
	// ------------------------------------------------------------------

	/** A shape's background: on unless switched off. */
	function shapeFill(pts, s) { return { k: 'fill', pts: pts, color: s.color, alpha: s.fill === false ? 0 : 0.2 }; }

	/** The drawing's text, centred at (x, y), when it has some. */
	function centreText(x, y, s) { return s.text ? [text(x, y, s.text, s.color, 'center', 'middle')] : []; }

	/** The unit normal of a-b on screen: a quarter turn from a-b. */
	function normal(a, b) {
		var dx = b[0] - a[0], dy = b[1] - a[1];
		var l = Math.sqrt(dx * dx + dy * dy) || 1;
		return [-dy / l, dx / l];
	}

	/** How far c lies from the line through a and b, along normal(a, b). */
	function offsetFrom(a, b, c) {
		var n = normal(a, b);
		return (c[0] - a[0]) * n[0] + (c[1] - a[1]) * n[1];
	}

	/** Points along the quadratic curve from a to b pulled toward control c. */
	function quadCurve(a, c, b, steps) {
		var out = [];
		for (var k = 0; k <= steps; k++) {
			var u = k / steps, v = 1 - u;
			out.push([v * v * a[0] + 2 * v * u * c[0] + u * u * b[0], v * v * a[1] + 2 * v * u * c[1] + u * u * b[1]]);
		}
		return out;
	}

	/** The point halfway along a quadratic curve: where its handle sits. */
	function curveMid(a, c, b) { return [(a[0] + 2 * c[0] + b[0]) / 4, (a[1] + 2 * c[1] + b[1]) / 4]; }

	/**
	 * The control point that makes the curve from a to b pass through m halfway
	 * along, in bar and price terms: what dragging a curve's handle sets.
	 */
	function controlThrough(a, b, m) { return { i: 2 * m.i - (a.i + b.i) / 2, p: 2 * m.p - (a.p + b.p) / 2 }; }

	/** A block arrow polygon from tail a to tip b. */
	function blockArrow(a, b) {
		var dx = b[0] - a[0], dy = b[1] - a[1];
		var len = Math.sqrt(dx * dx + dy * dy) || 1;
		var ux = dx / len, uy = dy / len, nx = -uy, ny = ux;
		var head = Math.min(len * 0.5, 28), hw = Math.max(6, head * 0.55), sw = hw * 0.4;
		var base = [b[0] - ux * head, b[1] - uy * head];
		var at2 = function (p, w) { return [p[0] + nx * w, p[1] + ny * w]; };
		return [at2(a, sw * 0.5), at2(base, sw), at2(base, hw), b, at2(base, -hw), at2(base, -sw), at2(a, -sw * 0.5)];
	}

	/** Text placed just beyond point a, on the side away from b. */
	function tailText(a, b, s) {
		if (!s.text) { return []; }
		var dx = b[0] - a[0], dy = b[1] - a[1];
		var len = Math.sqrt(dx * dx + dy * dy) || 1;
		var ux = dx / len, uy = dy / len;
		var align = ux > 0.3 ? 'right' : (ux < -0.3 ? 'left' : 'center');
		var base = uy > 0.3 ? 'bottom' : (uy < -0.3 ? 'top' : 'middle');
		return [text(a[0] - ux * 6, a[1] - uy * 6, s.text, s.color, align, base)];
	}

	/** A freehand stroke: brush or highlighter. Its handles are its two ends. */
	function buildStroke(alpha) {
		return function (P, s) {
			var pts = P.map(pt);
			var prims = [];
			if (!alpha && s.fill && pts.length > 2) { prims.push({ k: 'fill', pts: pts, color: s.color, alpha: 0.2 }); }
			prims.push({ k: 'path', pts: pts, color: s.color, width: s.width, dash: alpha ? 'solid' : s.dash, alpha: alpha, round: true, smooth: true });
			return { prims: prims, handles: [pts[0], pts[pts.length - 1]] };
		};
	}

	/** A freehand stroke's end handles move its first and last points. */
	function strokeEnds(points, k, point) {
		if (k === 0) { points[0] = point; } else { points[points.length - 1] = point; }
	}

	tool('brush', {
		label: 'Brush', group: 'brushes', section: 'Brushes', many: 'drag',
		defaults: { width: 2, fill: false }, settings: ['fill'],
		build: buildStroke(0), dragHandle: strokeEnds
	});
	tool('highlighter', {
		label: 'Highlighter', group: 'brushes', section: 'Brushes', many: 'drag',
		defaults: { color: '#ffeb3b', width: 20 }, widths: [10, 15, 20, 30, 40],
		build: buildStroke(0.4), dragHandle: strokeEnds
	});

	tool('arrowmarker', {
		label: 'Arrow marker', group: 'brushes', section: 'Arrows', settings: ['text'],
		build: function (P, s) {
			var a = pt(P[0]), b = pt(P[1]);
			var poly = blockArrow(a, b);
			return { prims: [
				{ k: 'fill', pts: poly, color: s.color, alpha: 0.85 },
				{ k: 'path', pts: poly, closed: true, color: s.color, width: 1 }
			].concat(tailText(a, b, s)) };
		}
	});
	tool('arrowline', {
		label: 'Arrow', group: 'brushes', section: 'Arrows', settings: ['text'],
		build: function (P, s) {
			var a = pt(P[0]), b = pt(P[1]);
			return { prims: [line(a, b, s), arrowHead(a, b, s.color, s.width)].concat(tailText(a, b, s)) };
		}
	});

	/** A fixed-size arrow pointing at the anchor: from below for up, from above for down. */
	function buildMark(up) {
		return function (P, s) {
			var x = P[0].x, y = P[0].y, d = up ? 1 : -1;
			var poly = [[x, y], [x + 10, y + 10 * d], [x + 4, y + 10 * d], [x + 4, y + 26 * d], [x - 4, y + 26 * d], [x - 4, y + 10 * d], [x - 10, y + 10 * d]];
			var prims = [
				{ k: 'fill', pts: poly, color: s.color, alpha: 1 },
				{ k: 'path', pts: poly, closed: true, color: s.color, width: 1 }
			];
			if (s.text) { prims.push(text(x, y + 30 * d, s.text, s.color, 'center', up ? 'top' : 'bottom')); }
			return { prims: prims };
		};
	}

	tool('arrowmarkup', {
		label: 'Arrow mark up', group: 'brushes', section: 'Arrows', clicks: 1,
		defaults: { color: GREEN_ZONE }, settings: ['text'], build: buildMark(true)
	});
	tool('arrowmarkdown', {
		label: 'Arrow mark down', group: 'brushes', section: 'Arrows', clicks: 1,
		defaults: { color: RED_ZONE }, settings: ['text'], build: buildMark(false)
	});

	tool('rectangle', {
		label: 'Rectangle', group: 'brushes', section: 'Shapes', shortcut: 'Alt+Shift+R',
		settings: ['fill', 'extend', 'text'],
		build: function (P, s) {
			var x0 = P[0].x, x1 = P[1].x, y0 = P[0].y, y1 = P[1].y;
			var xl = Math.min(x0, x1), xr = Math.max(x0, x1), yt = Math.min(y0, y1), yb = Math.max(y0, y1);
			if (s.extend_left) { xl = -FAR; }
			if (s.extend_right) { xr = FAR; }
			var box = [[xl, yt], [xr, yt], [xr, yb], [xl, yb]];
			var mx = (x0 + x1) / 2, my = (y0 + y1) / 2;
			return {
				prims: [shapeFill(box, s), { k: 'path', pts: box, closed: true, color: s.color, width: s.width, dash: s.dash }].concat(centreText(mx, my, s)),
				// Corners, then the middles of the sides: each moves only what it stands for.
				handles: [[x0, y0], [x1, y1], [x0, y1], [x1, y0], [x0, my], [x1, my], [mx, y0], [mx, y1]]
			};
		},
		dragHandle: function (points, k, point) {
			var a = points[0], b = points[1];
			if (k === 0) { points[0] = point; } else if (k === 1) { points[1] = point; }
			else if (k === 2) { a.t = point.t; b.p = point.p; } else if (k === 3) { b.t = point.t; a.p = point.p; }
			else if (k === 4) { a.t = point.t; } else if (k === 5) { b.t = point.t; }
			else if (k === 6) { a.p = point.p; } else { b.p = point.p; }
		}
	});

	/** Handles 0 and 1 are the first two anchors; any other sets the third. */
	function thirdHandle(points, k, point) { points[k < 2 ? k : 2] = point; }

	tool('rotatedrect', {
		label: 'Rotated rectangle', group: 'brushes', section: 'Shapes', clicks: 3, settings: ['fill', 'text'],
		build: function (P, s) {
			// The first two clicks are one side; the third sets how far the opposite side lies.
			var a = pt(P[0]), b = pt(P[1]);
			var n = normal(a, b), d = offsetFrom(a, b, pt(P[2]));
			var c = [b[0] + n[0] * d, b[1] + n[1] * d], e = [a[0] + n[0] * d, a[1] + n[1] * d];
			var box = [a, b, c, e];
			var m = mid(a, c);
			return {
				prims: [shapeFill(box, s), { k: 'path', pts: box, closed: true, color: s.color, width: s.width, dash: s.dash }].concat(centreText(m[0], m[1], s)),
				handles: [a, b, mid(c, e)]
			};
		},
		dragHandle: thirdHandle
	});

	tool('path', {
		label: 'Path', group: 'brushes', section: 'Shapes', many: 'click',
		build: function (P, s) {
			var pts = P.map(pt);
			var n = pts.length;
			return { prims: [{ k: 'path', pts: pts, color: s.color, width: s.width, dash: s.dash }, arrowHead(pts[n - 2], pts[n - 1], s.color, s.width)] };
		}
	});

	tool('circle', {
		label: 'Circle', group: 'brushes', section: 'Shapes', settings: ['fill', 'text'],
		build: function (P, s) {
			var r = Math.sqrt(Math.pow(P[1].x - P[0].x, 2) + Math.pow(P[1].y - P[0].y, 2));
			return { prims: [{
				k: 'ellipse', cx: P[0].x, cy: P[0].y, rx: r, ry: r, a0: 0, a1: Math.PI * 2,
				color: s.color, width: s.width, dash: s.dash, fillAlpha: s.fill === false ? 0 : 0.2
			}].concat(centreText(P[0].x, P[0].y, s)) };
		}
	});

	tool('ellipse', {
		label: 'Ellipse', group: 'brushes', section: 'Shapes', clicks: 3, settings: ['fill', 'text'],
		build: function (P, s) {
			// The first two clicks are the ends of one axis; the third how far the other reaches.
			var a = pt(P[0]), b = pt(P[1]);
			var m = mid(a, b), n = normal(a, b);
			var rx = Math.sqrt(Math.pow(b[0] - a[0], 2) + Math.pow(b[1] - a[1], 2)) / 2;
			var ry = Math.abs(offsetFrom(a, b, pt(P[2])));
			var prims = ry >= 1
				? [{ k: 'ellipse', cx: m[0], cy: m[1], rx: rx, ry: ry, rot: Math.atan2(b[1] - a[1], b[0] - a[0]), a0: 0, a1: Math.PI * 2,
					color: s.color, width: s.width, dash: s.dash, fillAlpha: s.fill === false ? 0 : 0.2 }]
				: [line(a, b, s)];
			return {
				prims: prims.concat(centreText(m[0], m[1], s)),
				handles: [a, b, [m[0] + n[0] * ry, m[1] + n[1] * ry], [m[0] - n[0] * ry, m[1] - n[1] * ry]]
			};
		},
		dragHandle: thirdHandle
	});

	tool('polyline', {
		label: 'Polyline', group: 'brushes', section: 'Shapes', many: 'click', closable: true, settings: ['fill'],
		build: function (P, s) {
			var pts = P.map(pt);
			var prims = [];
			if (s.closed && pts.length > 2) { prims.push(shapeFill(pts, s)); }
			prims.push({ k: 'path', pts: pts, closed: !!s.closed, color: s.color, width: s.width, dash: s.dash });
			return { prims: prims };
		}
	});

	tool('triangle', {
		label: 'Triangle', group: 'brushes', section: 'Shapes', clicks: 3, settings: ['fill'],
		build: function (P, s) {
			var pts = P.map(pt);
			return { prims: [shapeFill(pts, s), { k: 'path', pts: pts, closed: true, color: s.color, width: s.width, dash: s.dash }] };
		}
	});

	tool('arc', {
		label: 'Arc', group: 'brushes', section: 'Shapes', clicks: 3, settings: ['fill'],
		build: function (P, s) {
			// Half an ellipse on the line between the first two clicks, bulging out to the third.
			var a = pt(P[0]), b = pt(P[1]);
			var m = mid(a, b), n = normal(a, b);
			var d = offsetFrom(a, b, pt(P[2]));
			var rx = Math.sqrt(Math.pow(b[0] - a[0], 2) + Math.pow(b[1] - a[1], 2)) / 2;
			var top = [m[0] + n[0] * d, m[1] + n[1] * d];
			var prims = Math.abs(d) >= 1
				? [{ k: 'ellipse', cx: m[0], cy: m[1], rx: rx, ry: Math.abs(d), rot: Math.atan2(b[1] - a[1], b[0] - a[0]),
					a0: d > 0 ? 0 : Math.PI, a1: d > 0 ? Math.PI : Math.PI * 2,
					color: s.color, width: s.width, dash: s.dash, fillAlpha: s.fill === false ? 0 : 0.2 }]
				: [line(a, b, s)];
			return { prims: prims, handles: [a, b, top] };
		},
		dragHandle: thirdHandle
	});

	/** A new curve's control above (side 1) or below (-1) its middle: half the height between its ends, or a twentieth of the visible prices if more. */
	function curveControl(a, b, h, side) {
		var lift = Math.max(Math.abs(b.p - a.p), h.priceSpan() * 0.1) * 0.5 * side;
		return { i: (a.i + b.i) / 2, p: (a.p + b.p) / 2 + lift };
	}

	/** Bar and price for a stored point. */
	function ip(point, h) { return { i: h.indexOfTime(point.t), p: point.p }; }
	function stored(at, h) { return { t: h.timeOfIndex(Math.round(at.i)), p: at.p }; }

	tool('curve', {
		label: 'Curve', group: 'brushes', section: 'Shapes', clicks: 2, anchors: 3,
		expand: function (points, s, h) {
			var a = ip(points[0], h), b = ip(points[1], h);
			return [points[0], points[1], stored(curveControl(a, b, h, 1), h)];
		},
		build: function (P, s) {
			var a = pt(P[0]), b = pt(P[1]), c = pt(P[2]);
			return { prims: [{ k: 'path', pts: quadCurve(a, c, b, 32), color: s.color, width: s.width, dash: s.dash }], handles: [a, b, curveMid(a, c, b)] };
		},
		dragHandle: function (points, k, point, h) {
			if (k < 2) { points[k] = point; return; }
			points[2] = stored(controlThrough(ip(points[0], h), ip(points[1], h), ip(point, h)), h);
		}
	});

	tool('doublecurve', {
		label: 'Double curve', group: 'brushes', section: 'Shapes', clicks: 2, anchors: 4,
		expand: function (points, s, h) {
			// Two curves meeting halfway: the first bows up, the second down.
			var a = ip(points[0], h), b = ip(points[1], h);
			var m = { i: (a.i + b.i) / 2, p: (a.p + b.p) / 2 };
			return [points[0], points[1], stored(curveControl(a, m, h, 1), h), stored(curveControl(m, b, h, -1), h)];
		},
		build: function (P, s) {
			var a = pt(P[0]), b = pt(P[1]), c1 = pt(P[2]), c2 = pt(P[3]);
			var m = mid(a, b);
			var pts = quadCurve(a, c1, m, 24).concat(quadCurve(m, c2, b, 24).slice(1));
			return { prims: [{ k: 'path', pts: pts, color: s.color, width: s.width, dash: s.dash }], handles: [a, b, curveMid(a, c1, m), curveMid(m, c2, b)] };
		},
		dragHandle: function (points, k, point, h) {
			if (k < 2) { points[k] = point; return; }
			var a = ip(points[0], h), b = ip(points[1], h);
			var m = { i: (a.i + b.i) / 2, p: (a.p + b.p) / 2 };
			points[k] = stored(k === 2 ? controlThrough(a, m, ip(point, h)) : controlThrough(m, b, ip(point, h)), h);
		}
	});

	// ------------------------------------------------------------------
	// The toolbar's groups
	// ------------------------------------------------------------------

	var GROUPS = [
		{ key: 'lines', label: 'Line tools', first: 'trend' },
		{ key: 'fib', label: 'Fibonacci and Gann tools', first: 'fib' },
		{ key: 'patterns', label: 'Patterns', first: 'xabcd' },
		{ key: 'forecast', label: 'Forecasting and measuring tools', first: 'long' },
		{ key: 'brushes', label: 'Brushes, arrows and shapes', first: 'brush' }
	];

	var CURSORS = [
		{ key: 'cross', label: 'Cross' },
		{ key: 'dot', label: 'Dot' },
		{ key: 'arrow', label: 'Arrow' },
		{ key: 'eraser', label: 'Eraser' }
	];

	// ------------------------------------------------------------------
	// Arithmetic the tests pin
	// ------------------------------------------------------------------

	/**
	 * A least-squares line through the closes of bars from..to: price = a + b * i,
	 * the standard deviation of the closes about it, and Pearson's r.
	 */
	function regression(bars, from, to) {
		var n = to - from + 1;
		if (!(n >= 2)) { return null; }
		var sx = 0, sy = 0, sxx = 0, sxy = 0, syy = 0;
		for (var i = from; i <= to; i++) {
			var y = bars[i][4];
			sx += i; sy += y; sxx += i * i; sxy += i * y; syy += y * y;
		}
		var den = n * sxx - sx * sx;
		if (!den) { return null; }
		var b = (n * sxy - sx * sy) / den;
		var a = (sy - b * sx) / n;
		var ss = 0;
		for (i = from; i <= to; i++) {
			var e = bars[i][4] - (a + b * i);
			ss += e * e;
		}
		var vy = n * syy - sy * sy;
		var r = vy > 0 ? (n * sxy - sx * sy) / Math.sqrt(den * vy) : 0;
		return { a: a, b: b, sd: Math.sqrt(ss / n), r: r };
	}

	JM.tools = {
		TOOLS: TOOLS,
		ORDER: ORDER,
		GROUPS: GROUPS,
		CURSORS: CURSORS,
		ICON: ICON,
		regression: regression,
		volumeProfile: volumeProfile,
		anchoredVwap: anchoredVwap,
		tradeOutcome: tradeOutcome,
		measure: measure,
		positionQty: positionQty,
		forecastState: forecastState,
		legRatio: legRatio,
		trianglePoint: trianglePoint,
		waveLabel: waveLabel,
		repeats: repeats,
		sineY: sineY,
		ghostCandles: ghostCandles,
		controlThrough: controlThrough,
		patternCopy: patternCopy,
		pitchforkOrigin: pitchforkOrigin,
		priceOn: priceOn,
		shown: shown
	};
	if (typeof module !== 'undefined' && module.exports) {
		module.exports = JM.tools;
	}
})(typeof window !== 'undefined' ? window : globalThis);
