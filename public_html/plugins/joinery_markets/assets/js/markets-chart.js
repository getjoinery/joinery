/**
 * Joinery Markets — the chart.
 *
 * Draws candles and indicators on canvases and handles the mouse: zoom, pan,
 * the crosshair, stretching the price scale, resizing panes. It knows nothing
 * about the site it runs on: bars and indicator settings go in, callbacks come
 * out. Loading data, saving and the watchlist are markets-app.js; lines the
 * member draws are markets-drawings.js, which paints through addLayer() and
 * takes the mouse first through addMouseHandler().
 *
 * Layout: one pane for price, one under it per indicator that wants its own,
 * and a time axis along the bottom. Every pane has its price axis on the right
 * and a legend (DOM, so its buttons are real buttons) at the top left.
 *
 * The time axis counts bars, not minutes: position i is the i-th bar, and the
 * positions past the newest bar are the slots where future bars will open
 * (markets-math.js slotStep), so nights and weekends take no room.
 *
 * What an indicator may ask the chart to draw (the `plots` of
 * markets-indicators.js):
 *   line        data, color | colors[], width, breaks[], scale
 *   band        upper, lower, color, fill (opacity), breaks[]
 *   histogram   data, colors[], scale
 *   volume      data, up[]              (price pane, along the bottom)
 *   level       value, color, label, note, noteColor
 *   background  colors[]                (a tint per bar)
 *   zone        from, to, color         (a filled band between two values)
 *   guides      levels[{ value, color, dash }]
 *   tag         value, text, color      (a label at the right edge)
 *
 * @version 1.1.0
 */
(function (root) {
	'use strict';

	var JM = root.JoineryMarkets = root.JoineryMarkets || {};
	var M = JM.math;

	var AXIS_W = 70;
	var TIME_H = 26;
	var RIGHT_ROOM = 14;       // empty slots kept right of the newest bar
	var MIN_BAR_W = 0.6;
	var MAX_BAR_W = 60;
	var VOLUME_SHARE = 0.18;   // of the price pane's height
	var MIN_PANE_SHARE = 0.06;

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) { node.className = cls; }
		if (text !== undefined) { node.textContent = text; }
		return node;
	}

	function clamp(v, lo, hi) { return v < lo ? lo : (v > hi ? hi : v); }

	/** A step for axis labels: 1, 2, 2.5 or 5 times a power of ten, no smaller than `rough`. */
	function niceStep(rough) {
		if (!(rough > 0)) { return 1; }
		var pow = Math.pow(10, Math.floor(Math.log10(rough)));
		var n = rough / pow;
		return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10) * pow;
	}

	function Chart(container, options) {
		this.el = container;
		this.opts = options || {};
		this.bars = [];
		this.interval = '1m';
		this.extended = true;
		this.timezone = 'exchange';
		this.daily = [];
		this.instances = [];
		this.heights = {};
		this.view = { right: 0, barW: 7 };
		this.panes = [];
		this.cross = null;
		this.layers = [];
		this.mouseHandlers = [];
		this.tagSources = [];
		this.cursorMode = 'cross';
		this.future = [];
		this.title = { symbol: '', name: '' };
		this.watermark = null;
		this.message = null;
		this.colors = {};
		this.drawQueued = false;
		this.drag = null;
		this.needMoreAsked = false;

		this.el.classList.add('jy-markets-chartbox');
		this.build();

		var self = this;
		if (typeof ResizeObserver !== 'undefined') {
			this.observer = new ResizeObserver(function () { self.resize(); });
			this.observer.observe(this.el);
		}
		window.addEventListener('mouseup', function (e) { self.onUp(e); });
		window.addEventListener('mousemove', function (e) { if (self.drag) { self.onDragMove(e); } });
	}

	// ------------------------------------------------------------------
	// Public
	// ------------------------------------------------------------------

	/** Load a symbol's bars. The view jumps to the newest bar. */
	Chart.prototype.setData = function (bars, interval, extended) {
		this.bars = bars || [];
		this.interval = interval;
		this.extended = !!extended;
		this.future = [];
		this.needMoreAsked = false;
		this.view.right = this.bars.length - 1 + RIGHT_ROOM;
		this.panes.forEach(function (pane) { pane.scale.auto = true; });
		this.recompute();
		this.draw();
	};

	/**
	 * Replace the bars after a live tick, a refresh of the newest bars, or older
	 * bars arriving. `prepended` says how many bars were added at the front, so
	 * the view stays on what the member was looking at.
	 */
	Chart.prototype.updateBars = function (bars, prepended) {
		var before = this.bars.length;
		var following = this.view.right >= before - 1;
		this.bars = bars;
		this.future = [];
		if (prepended) {
			this.view.right += prepended;
			this.needMoreAsked = false;
		} else if (following && bars.length > before) {
			this.view.right += bars.length - before;
		}
		this.recompute();
		this.draw();
	};

	Chart.prototype.setDaily = function (daily) {
		this.daily = daily || [];
		this.recompute();
		this.draw();
	};

	/** [{ id, type, params, hidden }] in the member's order. */
	Chart.prototype.setIndicators = function (list) {
		var defs = JM.indicators.defs;
		var before = this.paneSignature();
		this.instances = list.filter(function (item) { return defs[item.type]; }).map(function (item) {
			return {
				id: item.id,
				type: item.type,
				def: defs[item.type],
				params: JM.indicators.resolveParams(item.type, item.params),
				hidden: !!item.hidden,
				out: null,
				plots: []
			};
		});
		if (this.paneSignature() !== before) {
			this.build();
		} else {
			this.buildLegends();
		}
		this.recompute();
		this.draw();
	};

	Chart.prototype.setHeights = function (heights) {
		this.heights = heights || {};
		this.applyHeights();
		this.resize();
	};

	Chart.prototype.setTimezone = function (zone) {
		this.timezone = zone === 'local' ? 'local' : 'exchange';
		this.draw();
	};

	Chart.prototype.setTitle = function (symbol, name) {
		this.title = { symbol: symbol || '', name: name || '' };
		this.draw();
	};

	Chart.prototype.setWatermark = function (text) {
		this.watermark = text || null;
		this.draw();
	};

	/** A line of text over the price pane ("Loading…", or why there is no chart). */
	Chart.prototype.setMessage = function (text) {
		this.message = text || null;
		this.draw();
	};

	Chart.prototype.scrollToLatest = function () {
		this.view.right = this.bars.length - 1 + RIGHT_ROOM;
		this.panes.forEach(function (pane) { pane.scale.auto = true; });
		this.draw();
	};

	/** fn(ctx, chart) paints over the price pane, after the candles. */
	Chart.prototype.addLayer = function (fn) { this.layers.push(fn); };

	/** { down(info), move(info), up(info), cursor(info) }: offered the price pane's mouse before the chart uses it. */
	Chart.prototype.addMouseHandler = function (handler) { this.mouseHandlers.push(handler); };

	/** fn() -> { prices: [{ value, color }], times: [{ t, color }] }: marks the price and time axes carry. */
	Chart.prototype.addTagSource = function (fn) { this.tagSources.push(fn); };

	/** How the mouse shows over the chart: 'cross' (crosshair lines), 'dot', 'arrow' (no crosshair) or 'eraser'. */
	Chart.prototype.setCursorMode = function (mode) {
		this.cursorMode = { cross: 1, dot: 1, arrow: 1, eraser: 1 }[mode] ? mode : 'cross';
		this.draw();
	};

	Chart.prototype.collectTags = function () {
		var out = { prices: [], times: [] };
		this.tagSources.forEach(function (fn) {
			var got = fn() || {};
			out.prices = out.prices.concat(got.prices || []);
			out.times = out.times.concat(got.times || []);
		});
		return out;
	};

	Chart.prototype.draw = function () {
		if (this.drawQueued) { return; }
		this.drawQueued = true;
		var self = this;
		(root.requestAnimationFrame || setTimeout)(function () {
			self.drawQueued = false;
			self.drawNow();
		});
	};

	// ---- coordinates (used by the drawings layer too) ---------------------

	Chart.prototype.mainPane = function () { return this.panes[0]; };

	Chart.prototype.plotWidth = function () {
		var pane = this.panes[0];
		return pane ? Math.max(10, pane.w - AXIS_W) : 10;
	};

	/** The x of the middle of position i. */
	Chart.prototype.xOfIndex = function (i) {
		return this.plotWidth() - (this.view.right - i) * this.view.barW;
	};

	Chart.prototype.indexOfX = function (x) {
		return this.view.right - (this.plotWidth() - x) / this.view.barW;
	};

	/** The time position i stands for: a bar's, or the slot a future (or older) bar would open in. */
	Chart.prototype.timeOfIndex = function (i) {
		var n = this.bars.length;
		if (!n) { return 0; }
		i = Math.round(i);
		if (i >= 0 && i < n) { return this.bars[i][0]; }
		if (i >= n) {
			var k = i - n;
			if (k > 20000) { k = 20000; }
			while (this.future.length <= k) {
				var from = this.future.length ? this.future[this.future.length - 1] : this.bars[n - 1][0];
				this.future.push(M.slotStep(from, 1, this.interval, this.extended));
			}
			return this.future[k];
		}
		return M.slotStep(this.bars[0][0], Math.max(i, -200000), this.interval, this.extended);
	};

	/** The position a time falls at: the bar that contains it, or a slot outside the loaded bars. */
	Chart.prototype.indexOfTime = function (t) {
		var n = this.bars.length;
		if (!n) { return 0; }
		var first = this.bars[0][0];
		var last = this.bars[n - 1][0];
		if (t < first) { return -M.slotsBetween(t, first, this.interval, this.extended); }
		if (t <= last) { return M.indexAtOrBefore(this.bars, t); }
		return n - 1 + M.slotsBetween(last, t, this.interval, this.extended);
	};

	Chart.prototype.yOfPrice = function (price, pane) {
		pane = pane || this.panes[0];
		var s = pane.scale;
		return pane.top + (s.max - price) / (s.max - s.min) * pane.plotH;
	};

	Chart.prototype.priceOfY = function (y, pane) {
		pane = pane || this.panes[0];
		var s = pane.scale;
		return s.max - (y - pane.top) / pane.plotH * (s.max - s.min);
	};

	Chart.prototype.formatPrice = function (value) {
		if (value === null || value === undefined || isNaN(value)) { return '–'; }
		var abs = Math.abs(value);
		return value.toFixed(abs >= 1 || abs === 0 ? 2 : 4);
	};

	// ------------------------------------------------------------------
	// Building the panes
	// ------------------------------------------------------------------

	Chart.prototype.paneSignature = function () {
		return this.instances.filter(function (inst) { return inst.def.pane === 'own'; })
			.map(function (inst) { return inst.id; }).join(',');
	};

	Chart.prototype.build = function () {
		var self = this;
		this.el.textContent = '';
		this.panes = [];

		var makePane = function (id, kind) {
			var node = el('div', 'jy-markets-pane');
			var canvas = el('canvas');
			var legend = el('div', 'jy-markets-legend');
			node.appendChild(canvas);
			node.appendChild(legend);
			var pane = {
				id: id, kind: kind, el: node, canvas: canvas, ctx: canvas.getContext('2d'), legend: legend,
				w: 0, h: 0, top: 0, plotH: 0,
				scale: { auto: true, min: 0, max: 1 }
			};
			self.bindPane(pane);
			self.panes.push(pane);
			return pane;
		};

		this.el.appendChild(makePane('main', 'main').el);
		this.instances.forEach(function (inst) {
			if (inst.def.pane !== 'own') { return; }
			var divider = el('div', 'jy-markets-divider');
			divider.setAttribute('role', 'separator');
			divider.setAttribute('aria-label', 'Resize pane');
			self.el.appendChild(divider);
			var pane = makePane(inst.id, 'own');
			self.el.appendChild(pane.el);
			self.bindDivider(divider, pane);
		});

		this.timeCanvas = el('canvas', 'jy-markets-timeaxis');
		this.el.appendChild(this.timeCanvas);

		this.applyHeights();
		this.buildLegends();
		this.resize();
	};

	Chart.prototype.applyHeights = function () {
		var own = this.panes.slice(1);
		var total = 0;
		var self = this;
		var shares = own.map(function (pane) {
			var share = parseFloat(self.heights[pane.id]);
			if (!(share >= MIN_PANE_SHARE)) { share = 0.13; }
			total += share;
			return share;
		});
		// Leave the price pane at least two fifths of the height.
		var squeeze = total > 0.6 ? 0.6 / total : 1;
		this.panes[0].el.style.flex = String(1 - total * squeeze);
		own.forEach(function (pane, i) { pane.el.style.flex = String(shares[i] * squeeze); });
	};

	Chart.prototype.buildLegends = function () {
		var self = this;
		this.panes.forEach(function (pane) {
			pane.legend.textContent = '';
			pane.rows = [];
			if (pane.kind === 'main') {
				var head = el('div', 'jy-markets-legend-row jy-markets-legend-title');
				pane.titleText = el('span', 'jy-markets-legend-name');
				pane.titleValues = el('span', 'jy-markets-legend-values');
				head.appendChild(pane.titleText);
				head.appendChild(pane.titleValues);
				pane.legend.appendChild(head);
			}
			self.instances.forEach(function (inst) {
				var mine = pane.kind === 'main' ? inst.def.pane === 'price' : inst.id === pane.id;
				if (!mine) { return; }
				var row = el('div', 'jy-markets-legend-row' + (inst.hidden ? ' is-hidden' : ''));
				var name = el('span', 'jy-markets-legend-name', inst.def.title(inst.params));
				var values = el('span', 'jy-markets-legend-values');
				var tools = el('span', 'jy-markets-legend-tools');
				[
					['hide', inst.hidden ? 'Show' : 'Hide', inst.hidden ? '○' : '◉'],
					['settings', 'Settings', '⚙'],
					['remove', 'Remove', '✕']
				].forEach(function (spec) {
					if (spec[0] === 'settings' && !inst.def.params.length) { return; }
					var button = el('button', 'jy-markets-legend-btn', spec[2]);
					button.type = 'button';
					button.title = spec[1] + ' ' + inst.def.name;
					button.setAttribute('aria-label', spec[1] + ' ' + inst.def.title(inst.params));
					button.addEventListener('click', function (e) {
						e.stopPropagation();
						if (self.opts.onIndicatorAction) { self.opts.onIndicatorAction(inst.id, spec[0]); }
					});
					tools.appendChild(button);
				});
				row.appendChild(name);
				row.appendChild(values);
				row.appendChild(tools);
				pane.legend.appendChild(row);
				pane.rows.push({ inst: inst, values: values, last: '' });
			});
		});
	};

	Chart.prototype.resize = function () {
		var ratio = root.devicePixelRatio || 1;
		this.ratio = ratio;
		var self = this;
		var size = function (canvas, w, h) {
			canvas.width = Math.max(1, Math.round(w * ratio));
			canvas.height = Math.max(1, Math.round(h * ratio));
			canvas.style.width = w + 'px';
			canvas.style.height = h + 'px';
		};
		this.panes.forEach(function (pane) {
			var rect = pane.el.getBoundingClientRect();
			pane.w = Math.floor(rect.width);
			pane.h = Math.floor(rect.height);
			size(pane.canvas, pane.w, pane.h);
			pane.top = pane.kind === 'main' ? 8 : 4;
			pane.plotH = Math.max(10, pane.h - pane.top - (pane.kind === 'main' ? 8 : 4));
		});
		this.timeW = Math.floor(this.el.getBoundingClientRect().width);
		size(this.timeCanvas, this.timeW, TIME_H);
		var style = getComputedStyle(this.el);
		var read = function (name, fallback) {
			var v = style.getPropertyValue(name).trim();
			return v || fallback;
		};
		this.colors = {
			bg: read('--jy-markets-bg', '#ffffff'),
			grid: read('--jy-markets-grid', '#eef0f3'),
			axis: read('--jy-markets-axis', '#d5d9df'),
			text: read('--jy-markets-text', '#4a5261'),
			up: read('--jy-markets-up', '#26a69a'),
			down: read('--jy-markets-down', '#ef5350'),
			cross: read('--jy-markets-cross', '#8a93a3'),
			pre: read('--jy-markets-pre', 'rgba(255,170,40,0.09)'),
			post: read('--jy-markets-post', 'rgba(64,128,255,0.08)'),
			font: read('--jy-markets-font', '12px system-ui, -apple-system, "Segoe UI", sans-serif')
		};
		self.drawNow();
	};

	// ------------------------------------------------------------------
	// Indicator numbers
	// ------------------------------------------------------------------

	Chart.prototype.recompute = function () {
		var n = this.bars.length;
		var last = n ? this.bars[n - 1] : null;
		var ctx = {
			bars: this.bars,
			daily: this.daily,
			lastPrice: last ? last[4] : NaN,
			today: last ? M.dayStart(last[0]) : 0,
			interval: this.interval,
			extended: this.extended
		};
		this.instances.forEach(function (inst) {
			try {
				inst.out = inst.def.compute(ctx, inst.params);
				inst.plots = inst.hidden ? [] : inst.def.plots(inst.params, inst.out);
			} catch (e) {
				inst.out = null;
				inst.plots = [];
				if (root.console) { root.console.error('Indicator ' + inst.type + ' failed', e); }
			}
		});
	};

	// ------------------------------------------------------------------
	// Drawing
	// ------------------------------------------------------------------

	Chart.prototype.visibleRange = function () {
		var from = Math.floor(this.indexOfX(0)) - 1;
		var to = Math.ceil(this.view.right) + 1;
		return { from: Math.max(0, from), to: Math.min(this.bars.length - 1, to), rawFrom: from, rawTo: to };
	};

	Chart.prototype.drawNow = function () {
		if (!this.panes.length || !this.panes[0].w) { return; }
		var self = this;
		var range = this.visibleRange();

		// Ask for older bars as the view nears the left edge of what is loaded.
		if (this.bars.length && range.rawFrom < 150 && !this.needMoreAsked && this.opts.onNeedMore) {
			this.needMoreAsked = true;
			this.opts.onNeedMore();
		}

		this.panes.forEach(function (pane) {
			var plots = [];
			self.instances.forEach(function (inst) {
				var mine = pane.kind === 'main' ? inst.def.pane === 'price' : inst.id === pane.id;
				if (mine) { plots = plots.concat(inst.plots); }
			});
			self.fitScale(pane, plots, range);
			self.drawPane(pane, plots, range);
		});
		this.drawTimeAxis(range);
		this.updateLegends();
	};

	/** Set a pane's price scale from what is visible, unless the member has stretched it by hand. */
	Chart.prototype.fitScale = function (pane, plots, range) {
		if (!pane.scale.auto) { return; }
		var lo = Infinity, hi = -Infinity;
		var i;
		var fixed = null;
		if (pane.kind === 'main') {
			for (i = range.from; i <= range.to; i++) {
				if (this.bars[i][3] < lo) { lo = this.bars[i][3]; }
				if (this.bars[i][2] > hi) { hi = this.bars[i][2]; }
			}
		} else {
			var inst = this.instanceOf(pane.id);
			if (inst && inst.def.range) { fixed = inst.def.range(inst.params); }
		}
		if (fixed) {
			pane.scale.min = fixed.min;
			pane.scale.max = fixed.max;
			return;
		}
		plots.forEach(function (plot) {
			if (!plot.scale || !plot.data) { return; }
			for (var k = range.from; k <= range.to; k++) {
				var v = plot.data[k];
				if (v === undefined || isNaN(v)) { continue; }
				if (v < lo) { lo = v; }
				if (v > hi) { hi = v; }
			}
		});
		if (pane.kind !== 'main') {
			plots.forEach(function (plot) {
				if (plot.kind !== 'guides') { return; }
				plot.levels.forEach(function (level) {
					if (level.value < lo) { lo = level.value; }
					if (level.value > hi) { hi = level.value; }
				});
			});
		}
		if (!isFinite(lo) || !isFinite(hi)) { lo = 0; hi = 1; }
		if (pane.kind === 'main') {
			// A day-average level close to the action is kept in view; one far
			// away is not allowed to flatten the candles.
			var span = (hi - lo) || hi * 0.01 || 1;
			plots.forEach(function (plot) {
				if (plot.kind !== 'level' || isNaN(plot.value)) { return; }
				if (plot.value < lo && lo - plot.value < span * 1.5) { lo = plot.value; }
				if (plot.value > hi && plot.value - hi < span * 1.5) { hi = plot.value; }
			});
		}
		if (hi === lo) { hi += Math.abs(hi) * 0.01 || 1; lo -= Math.abs(lo) * 0.01 || 1; }
		var pad = (hi - lo) * (pane.kind === 'main' ? 0.08 : 0.12);
		pane.scale.min = lo - pad * (pane.kind === 'main' ? 2.2 : 1);
		pane.scale.max = hi + pad;
	};

	Chart.prototype.instanceOf = function (id) {
		for (var i = 0; i < this.instances.length; i++) {
			if (this.instances[i].id === id) { return this.instances[i]; }
		}
		return null;
	};

	Chart.prototype.drawPane = function (pane, plots, range) {
		var ctx = pane.ctx;
		var c = this.colors;
		var self = this;
		var plotW = pane.w - AXIS_W;
		var barW = this.view.barW;
		ctx.setTransform(this.ratio, 0, 0, this.ratio, 0, 0);
		ctx.fillStyle = c.bg;
		ctx.fillRect(0, 0, pane.w, pane.h);
		ctx.font = c.font;
		ctx.textBaseline = 'middle';

		var x = function (i) { return self.xOfIndex(i); };
		var y = function (v) { return self.yOfPrice(v, pane); };

		ctx.save();
		ctx.beginPath();
		ctx.rect(0, 0, plotW, pane.h);
		ctx.clip();

		// Sessions outside regular hours, shaded.
		if (M.isIntraday(this.interval)) {
			var runStart = null, runKind = null;
			var flush = function (endIndex) {
				if (runKind && runKind !== 'regular') {
					ctx.fillStyle = runKind === 'pre' ? c.pre : c.post;
					ctx.fillRect(x(runStart) - barW / 2, 0, (endIndex - runStart + 1) * barW, pane.h);
				}
			};
			for (var s = range.from; s <= range.to; s++) {
				var kind = M.session(this.bars[s][0]);
				if (kind !== runKind) {
					if (runStart !== null) { flush(s - 1); }
					runStart = s;
					runKind = kind;
				}
			}
			if (runStart !== null) { flush(range.to); }
		}

		// Per-bar tints an indicator asked for.
		plots.forEach(function (plot) {
			if (plot.kind !== 'background') { return; }
			var start = null, color = null;
			for (var i = range.from; i <= range.to + 1; i++) {
				var now = i <= range.to ? plot.colors[i] : null;
				if (now !== color) {
					if (color) {
						ctx.fillStyle = color;
						ctx.fillRect(x(start) - barW / 2, 0, (i - start) * barW, pane.h);
					}
					start = i;
					color = now;
				}
			}
		});

		// Horizontal grid and the price labels' positions.
		var ticks = this.priceTicks(pane);
		ctx.strokeStyle = c.grid;
		ctx.lineWidth = 1;
		ctx.beginPath();
		ticks.forEach(function (value) {
			var yy = Math.round(y(value)) + 0.5;
			ctx.moveTo(0, yy);
			ctx.lineTo(plotW, yy);
		});
		ctx.stroke();

		plots.forEach(function (plot) {
			if (plot.kind === 'zone') {
				ctx.fillStyle = plot.color;
				ctx.fillRect(0, y(plot.to), plotW, y(plot.from) - y(plot.to));
			}
		});
		plots.forEach(function (plot) {
			if (plot.kind !== 'guides') { return; }
			plot.levels.forEach(function (level) {
				ctx.strokeStyle = level.color;
				ctx.setLineDash(level.dash || []);
				ctx.beginPath();
				var yy = Math.round(y(level.value)) + 0.5;
				ctx.moveTo(0, yy);
				ctx.lineTo(plotW, yy);
				ctx.stroke();
			});
			ctx.setLineDash([]);
		});

		// Volume along the bottom of the price pane.
		plots.forEach(function (plot) {
			if (plot.kind !== 'volume') { return; }
			var top = 0;
			for (var i = range.from; i <= range.to; i++) {
				if (plot.data[i] > top) { top = plot.data[i]; }
			}
			if (!top) { return; }
			var maxH = pane.h * VOLUME_SHARE;
			var w = Math.max(1, barW * 0.7);
			ctx.globalAlpha = 0.45;
			for (var k = range.from; k <= range.to; k++) {
				var h = plot.data[k] / top * maxH;
				ctx.fillStyle = plot.up[k] ? c.up : c.down;
				ctx.fillRect(x(k) - w / 2, pane.h - h, w, h);
			}
			ctx.globalAlpha = 1;
		});

		plots.forEach(function (plot) {
			if (plot.kind === 'band') { self.drawBand(ctx, plot, range, x, y); }
		});
		plots.forEach(function (plot) {
			if (plot.kind === 'histogram') {
				var zero = y(0);
				var w = Math.max(1, barW * 0.7);
				for (var i = range.from; i <= range.to; i++) {
					var v = plot.data[i];
					if (v === undefined || isNaN(v)) { continue; }
					ctx.fillStyle = plot.colors[i] || c.text;
					var yy = y(v);
					ctx.fillRect(x(i) - w / 2, Math.min(yy, zero), w, Math.max(1, Math.abs(yy - zero)));
				}
			}
		});

		if (pane.kind === 'main') { this.drawCandles(ctx, range, x, y); }

		plots.forEach(function (plot) {
			if (plot.kind === 'line') { self.drawLine(ctx, plot, range, x, y); }
		});

		plots.forEach(function (plot) {
			if (plot.kind !== 'level') { return; }
			ctx.strokeStyle = plot.color;
			ctx.lineWidth = 2;
			ctx.beginPath();
			var yy = Math.round(y(plot.value)) + 0.5;
			ctx.moveTo(0, yy);
			ctx.lineTo(plotW, yy);
			ctx.stroke();
			ctx.lineWidth = 1;
		});

		if (pane.kind === 'main') {
			// Level labels, stacked up from the bottom right like notes in a margin.
			var labelY = pane.h - 14;
			plots.forEach(function (plot) {
				if (plot.kind !== 'level') { return; }
				ctx.font = '600 15px ' + c.font.replace(/^[^ ]+ /, '');
				var noteW = plot.note ? ctx.measureText(plot.note).width + 10 : 0;
				var labelW = ctx.measureText(plot.label).width;
				ctx.fillStyle = 'rgba(255,255,255,0.82)';
				ctx.fillRect(plotW - 20 - noteW - labelW, labelY - 10, labelW + noteW + 12, 20);
				ctx.textAlign = 'right';
				if (plot.note) {
					ctx.fillStyle = plot.noteColor || c.text;
					ctx.fillText(plot.note, plotW - 14, labelY);
				}
				ctx.fillStyle = c.text;
				ctx.fillText(plot.label, plotW - 14 - noteW, labelY);
				labelY -= 20;
			});
			ctx.font = c.font;
			ctx.textAlign = 'left';

			if (this.watermark) {
				ctx.save();
				ctx.font = '700 ' + Math.round(Math.min(plotW / 6, pane.h / 3)) + 'px ' + c.font.replace(/^[^ ]+ /, '');
				ctx.textAlign = 'center';
				ctx.fillStyle = 'rgba(120,130,150,0.10)';
				ctx.fillText(this.watermark, plotW / 2, pane.h / 2);
				ctx.restore();
			}

			this.layers.forEach(function (layer) {
				ctx.save();
				layer(ctx, self);
				ctx.restore();
			});

			// The newest price, as a dotted line across.
			if (this.bars.length) {
				var lastBar = this.bars[this.bars.length - 1];
				ctx.strokeStyle = lastBar[4] >= lastBar[1] ? c.up : c.down;
				ctx.setLineDash([1, 3]);
				ctx.beginPath();
				var ly = Math.round(y(lastBar[4])) + 0.5;
				ctx.moveTo(0, ly);
				ctx.lineTo(plotW, ly);
				ctx.stroke();
				ctx.setLineDash([]);
			}

			if (this.message) {
				ctx.fillStyle = c.text;
				ctx.textAlign = 'center';
				ctx.font = '14px ' + c.font.replace(/^[^ ]+ /, '');
				ctx.fillText(this.message, plotW / 2, pane.h / 2);
				ctx.font = c.font;
				ctx.textAlign = 'left';
			}
		}

		// Crosshair.
		if (this.cross && this.cursorMode === 'dot' && this.cross.pane === pane) {
			ctx.fillStyle = c.cross;
			ctx.beginPath();
			ctx.arc(x(this.cross.index), this.cross.y, 3, 0, Math.PI * 2);
			ctx.fill();
		}
		if (this.cross && (this.cursorMode === 'cross' || this.cursorMode === 'eraser')) {
			ctx.strokeStyle = c.cross;
			ctx.setLineDash([4, 4]);
			ctx.beginPath();
			var cx = Math.round(x(this.cross.index)) + 0.5;
			ctx.moveTo(cx, 0);
			ctx.lineTo(cx, pane.h);
			if (this.cross.pane === pane) {
				var cy = Math.round(this.cross.y) + 0.5;
				ctx.moveTo(0, cy);
				ctx.lineTo(plotW, cy);
			}
			ctx.stroke();
			ctx.setLineDash([]);
		}
		ctx.restore();

		// The price axis.
		ctx.fillStyle = c.bg;
		ctx.fillRect(plotW, 0, AXIS_W, pane.h);
		ctx.strokeStyle = c.axis;
		ctx.beginPath();
		ctx.moveTo(plotW + 0.5, 0);
		ctx.lineTo(plotW + 0.5, pane.h);
		ctx.stroke();
		ctx.fillStyle = c.text;
		ctx.textAlign = 'left';
		ticks.forEach(function (value) {
			ctx.fillText(self.formatAxis(value, pane), plotW + 8, y(value));
		});

		var tag = function (value, text, color, sub) {
			var yy = clamp(y(value), 9, pane.h - 9);
			var h = sub ? 30 : 18;
			ctx.fillStyle = color;
			ctx.fillRect(plotW + 1, yy - 9, AXIS_W - 1, h);
			ctx.fillStyle = '#ffffff';
			ctx.fillText(text, plotW + 8, yy);
			if (sub) { ctx.fillText(sub, plotW + 8, yy + 13); }
		};
		plots.forEach(function (plot) {
			if (plot.kind === 'level' && !isNaN(plot.value)) { tag(plot.value, self.formatPrice(plot.value), plot.color); }
			if (plot.kind === 'tag' && !isNaN(plot.value)) { tag(plot.value, plot.text, plot.color); }
		});
		if (pane.kind === 'main') {
			this.collectTags().prices.forEach(function (mark) {
				if (isFinite(mark.value)) { tag(mark.value, self.formatPrice(mark.value), mark.color); }
			});
		}
		if (pane.kind === 'main' && this.bars.length) {
			var newest = this.bars[this.bars.length - 1];
			tag(newest[4], this.formatPrice(newest[4]), newest[4] >= newest[1] ? c.up : c.down, this.countdown());
		}
		if (this.cross && this.cross.pane === pane) {
			tag(this.priceOfY(this.cross.y, pane), this.formatAxis(this.priceOfY(this.cross.y, pane), pane), '#4a5261');
		}

		// Pane edge.
		ctx.strokeStyle = c.axis;
		ctx.beginPath();
		ctx.moveTo(0, pane.h - 0.5);
		ctx.lineTo(pane.w, pane.h - 0.5);
		ctx.stroke();
	};

	Chart.prototype.formatAxis = function (value, pane) {
		if (pane.kind === 'main') { return this.formatPrice(value); }
		var span = pane.scale.max - pane.scale.min;
		return value.toFixed(span < 0.5 ? 4 : span < 20 ? 2 : (span < 200 ? 1 : 0));
	};

	Chart.prototype.priceTicks = function (pane) {
		var span = pane.scale.max - pane.scale.min;
		var wanted = Math.max(2, Math.floor(pane.plotH / (pane.kind === 'main' ? 46 : 30)));
		var step = niceStep(span / wanted);
		var out = [];
		var start = Math.ceil(pane.scale.min / step) * step;
		for (var v = start; v <= pane.scale.max && out.length < 60; v += step) {
			out.push(Math.abs(v) < step / 1e6 ? 0 : v);
		}
		return out;
	};

	/** What is left of the newest bar, as m:ss, while it is still forming. */
	Chart.prototype.countdown = function () {
		if (!this.opts.now || !this.bars.length || !M.isIntraday(this.interval)) { return ''; }
		var left = M.slotEnd(this.bars[this.bars.length - 1][0], this.interval) - this.opts.now();
		if (!(left > 0) || left > M.INTERVALS[this.interval].seconds) { return ''; }
		left = Math.floor(left);
		var h = Math.floor(left / 3600);
		var m = Math.floor((left % 3600) / 60);
		var s = left % 60;
		return (h ? h + ':' + (m < 10 ? '0' : '') : '') + m + ':' + (s < 10 ? '0' : '') + s;
	};

	Chart.prototype.drawCandles = function (ctx, range, x, y) {
		var c = this.colors;
		var barW = this.view.barW;
		var body = Math.max(1, Math.floor(barW * 0.7));
		var thin = barW < 3;
		for (var pass = 0; pass < 2; pass++) {
			var up = pass === 0;
			ctx.fillStyle = ctx.strokeStyle = up ? c.up : c.down;
			ctx.beginPath();
			for (var i = range.from; i <= range.to; i++) {
				var b = this.bars[i];
				if ((b[4] >= b[1]) !== up) { continue; }
				var cx = Math.round(x(i)) + 0.5;
				ctx.moveTo(cx, y(b[2]));
				ctx.lineTo(cx, y(b[3]));
				if (!thin) {
					var top = y(Math.max(b[1], b[4]));
					var h = Math.max(1, y(Math.min(b[1], b[4])) - top);
					ctx.rect(Math.round(cx - body / 2 - 0.5), top, body, h);
				}
			}
			ctx.stroke();
			if (!thin) { ctx.fill(); }
		}
	};

	Chart.prototype.drawLine = function (ctx, plot, range, x, y) {
		var breaks = {};
		(plot.breaks || []).forEach(function (i) { breaks[i] = true; });
		ctx.lineWidth = plot.width || 1;
		ctx.lineJoin = 'round';
		var from = Math.max(0, range.from - 1);
		var open = false;
		var color = null;
		for (var i = from; i <= range.to; i++) {
			var v = plot.data[i];
			if (v === undefined || isNaN(v)) {
				if (open) { ctx.stroke(); open = false; }
				continue;
			}
			var wanted = plot.colors ? (plot.colors[i] || plot.color) : plot.color;
			if (!open || breaks[i]) {
				if (open) { ctx.stroke(); }
				ctx.beginPath();
				ctx.strokeStyle = color = wanted;
				ctx.moveTo(x(i), y(v));
				open = true;
			} else if (wanted !== color) {
				// A colour change: finish this stretch at the point and carry on from it.
				ctx.lineTo(x(i), y(v));
				ctx.stroke();
				ctx.beginPath();
				ctx.strokeStyle = color = wanted;
				ctx.moveTo(x(i), y(v));
			} else {
				ctx.lineTo(x(i), y(v));
			}
		}
		if (open) { ctx.stroke(); }
		ctx.lineWidth = 1;
	};

	Chart.prototype.drawBand = function (ctx, plot, range, x, y) {
		var breaks = {};
		(plot.breaks || []).forEach(function (i) { breaks[i] = true; });
		var from = Math.max(0, range.from - 1);
		var run = [];
		var flush = function () {
			if (run.length < 2) { run = []; return; }
			ctx.beginPath();
			run.forEach(function (i, n) {
				if (n === 0) { ctx.moveTo(x(i), y(plot.upper[i])); } else { ctx.lineTo(x(i), y(plot.upper[i])); }
			});
			for (var k = run.length - 1; k >= 0; k--) { ctx.lineTo(x(run[k]), y(plot.lower[run[k]])); }
			ctx.closePath();
			ctx.globalAlpha = plot.fill || 0.08;
			ctx.fillStyle = plot.color;
			ctx.fill();
			ctx.globalAlpha = 1;
			ctx.strokeStyle = plot.color;
			ctx.beginPath();
			run.forEach(function (i, n) {
				if (n === 0) { ctx.moveTo(x(i), y(plot.upper[i])); } else { ctx.lineTo(x(i), y(plot.upper[i])); }
			});
			ctx.stroke();
			ctx.beginPath();
			run.forEach(function (i, n) {
				if (n === 0) { ctx.moveTo(x(i), y(plot.lower[i])); } else { ctx.lineTo(x(i), y(plot.lower[i])); }
			});
			ctx.stroke();
			run = [];
		};
		for (var i = from; i <= range.to; i++) {
			var ok = !isNaN(plot.upper[i]) && !isNaN(plot.lower[i]) && plot.upper[i] !== undefined;
			if (!ok || breaks[i]) { flush(); }
			if (ok) { run.push(i); }
		}
		flush();
	};

	// ---- time axis --------------------------------------------------------

	Chart.prototype.shifted = function (t) {
		// A Date whose UTC fields read as the wanted zone's wall clock.
		if (this.timezone === 'local') {
			return new Date((t - new Date(t * 1000).getTimezoneOffset() * 60) * 1000);
		}
		return new Date((t + M.offset(t)) * 1000);
	};

	var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
	var DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

	function two(n) { return (n < 10 ? '0' : '') + n; }

	Chart.prototype.formatClock = function (d) {
		return two(d.getUTCHours()) + ':' + two(d.getUTCMinutes());
	};

	Chart.prototype.formatFull = function (t) {
		var d = this.shifted(t);
		var date = DAYS[d.getUTCDay()] + ' ' + two(d.getUTCDate()) + ' ' + MONTHS[d.getUTCMonth()] + " '" + String(d.getUTCFullYear()).slice(2);
		return M.isIntraday(this.interval) ? date + '  ' + this.formatClock(d) : date;
	};

	Chart.prototype.drawTimeAxis = function (range) {
		var ctx = this.timeCanvas.getContext('2d');
		var c = this.colors;
		var plotW = this.plotWidth();
		var self = this;
		ctx.setTransform(this.ratio, 0, 0, this.ratio, 0, 0);
		ctx.fillStyle = c.bg;
		ctx.fillRect(0, 0, this.timeW, TIME_H);
		ctx.font = c.font;
		ctx.textBaseline = 'middle';
		ctx.textAlign = 'center';
		if (!this.bars.length) { return; }

		// Every visible position is a candidate label, weighted by how round its
		// time is; the heaviest are placed first and the rest fit around them.
		var intraday = M.isIntraday(this.interval);
		var candidates = [];
		var prev = null;
		var first = Math.max(range.rawFrom, -500);
		var last = Math.min(range.rawTo, this.bars.length + 2000);
		var stride = Math.max(1, Math.floor(8 / this.view.barW));
		for (var i = first; i <= last; i++) {
			var t = this.timeOfIndex(i);
			var d = this.shifted(t);
			var weight = 0, text = '';
			if (prev) {
				if (d.getUTCFullYear() !== prev.getUTCFullYear()) {
					weight = 100; text = String(d.getUTCFullYear());
				} else if (d.getUTCMonth() !== prev.getUTCMonth()) {
					weight = 90; text = MONTHS[d.getUTCMonth()];
				} else if (d.getUTCDate() !== prev.getUTCDate()) {
					weight = intraday ? 80 : (this.interval === 'D' ? (d.getUTCDay() === 1 ? 40 : 20) : 30);
					text = String(d.getUTCDate());
				} else if (intraday) {
					var minutes = d.getUTCHours() * 60 + d.getUTCMinutes();
					weight = minutes % 240 === 0 ? 70 : minutes % 60 === 0 ? 60 : minutes % 30 === 0 ? 50
						: minutes % 15 === 0 ? 40 : minutes % 5 === 0 ? 30 : 20;
					text = this.formatClock(d);
				}
			}
			prev = d;
			if (weight && (weight >= 50 || i % stride === 0)) {
				candidates.push({ x: this.xOfIndex(i), weight: weight, text: text, bold: weight >= 80 });
			}
		}
		candidates.sort(function (a, b) { return b.weight - a.weight; });
		var placed = [];
		candidates.forEach(function (cand) {
			if (cand.x < 20 || cand.x > plotW - 10) { return; }
			for (var k = 0; k < placed.length; k++) {
				if (Math.abs(placed[k].x - cand.x) < 64) { return; }
			}
			placed.push(cand);
		});
		placed.forEach(function (label) {
			ctx.fillStyle = c.text;
			ctx.font = (label.bold ? '600 ' : '') + c.font;
			ctx.fillText(label.text, label.x, TIME_H / 2);
		});
		ctx.font = c.font;

		this.collectTags().times.forEach(function (mark) {
			var label = self.formatFull(mark.t);
			var lw = ctx.measureText(label).width + 16;
			var lx = clamp(self.xOfIndex(self.indexOfTime(mark.t)), lw / 2, plotW - lw / 2);
			ctx.fillStyle = mark.color;
			ctx.fillRect(lx - lw / 2, 2, lw, TIME_H - 4);
			ctx.fillStyle = '#ffffff';
			ctx.fillText(label, lx, TIME_H / 2);
		});
		if (this.cross) {
			var text = this.formatFull(this.timeOfIndex(this.cross.index));
			var w = ctx.measureText(text).width + 16;
			var x = clamp(this.xOfIndex(this.cross.index), w / 2, plotW - w / 2);
			ctx.fillStyle = '#4a5261';
			ctx.fillRect(x - w / 2, 2, w, TIME_H - 4);
			ctx.fillStyle = '#ffffff';
			ctx.fillText(text, x, TIME_H / 2);
		}
		// The corner under the price axis.
		ctx.fillStyle = c.bg;
		ctx.fillRect(plotW, 0, self.timeW - plotW, TIME_H);
	};

	// ---- legends -------------------------------------------------------------

	Chart.prototype.updateLegends = function () {
		var n = this.bars.length;
		var at = this.cross ? clamp(Math.round(this.cross.index), 0, n - 1) : n - 1;
		var main = this.panes[0];
		var self = this;
		if (main.titleText) {
			var label = this.title.symbol + (this.title.name ? '  ' + this.title.name : '') + '  ·  ' + M.INTERVALS[this.interval].label;
			if (main.titleText.textContent !== label) { main.titleText.textContent = label; }
			var text = '';
			if (n && at >= 0) {
				var b = this.bars[at];
				var prevClose = at > 0 ? this.bars[at - 1][4] : b[1];
				var change = b[4] - prevClose;
				text = 'O ' + this.formatPrice(b[1]) + '  H ' + this.formatPrice(b[2]) + '  L ' + this.formatPrice(b[3]) +
					'  C ' + this.formatPrice(b[4]) + '  ' + (change >= 0 ? '+' : '') + this.formatPrice(change) +
					' (' + (change >= 0 ? '+' : '') + (prevClose ? (change / prevClose * 100).toFixed(2) : '0.00') + '%)';
				main.titleValues.style.color = b[4] >= b[1] ? this.colors.up : this.colors.down;
			}
			if (main.titleValues.textContent !== text) { main.titleValues.textContent = text; }
		}
		this.panes.forEach(function (pane) {
			(pane.rows || []).forEach(function (row) {
				var inst = row.inst;
				var parts = [];
				if (inst.out && at >= 0) {
					try { parts = inst.def.values(inst.params, inst.out, at) || []; } catch (e) { parts = []; }
				}
				var key = parts.map(function (p) { return p.text + p.color; }).join('|');
				if (key === row.last) { return; }
				row.last = key;
				row.values.textContent = '';
				parts.forEach(function (part) {
					var span = el('span', null, part.text);
					span.style.color = part.color || self.colors.text;
					row.values.appendChild(span);
				});
			});
		});
	};

	// ------------------------------------------------------------------
	// Mouse
	// ------------------------------------------------------------------

	Chart.prototype.info = function (pane, e) {
		var rect = pane.canvas.getBoundingClientRect();
		var x = e.clientX - rect.left;
		var y = e.clientY - rect.top;
		var index = Math.round(this.indexOfX(x));
		return {
			pane: pane, x: x, y: y, event: e,
			inPlot: x < pane.w - AXIS_W,
			index: index,
			time: this.timeOfIndex(index),
			price: this.priceOfY(y, pane)
		};
	};

	Chart.prototype.bindPane = function (pane) {
		var self = this;
		var canvas = pane.canvas;

		canvas.addEventListener('wheel', function (e) {
			e.preventDefault();
			var info = self.info(pane, e);
			var factor = Math.exp(-e.deltaY * 0.0015);
			var anchor = self.indexOfX(Math.min(info.x, self.plotWidth()));
			var barW = clamp(self.view.barW * factor, MIN_BAR_W, MAX_BAR_W);
			self.view.barW = barW;
			self.view.right = anchor + (self.plotWidth() - Math.min(info.x, self.plotWidth())) / barW;
			self.clampView();
			self.draw();
		}, { passive: false });

		canvas.addEventListener('mousedown', function (e) {
			if (e.button !== 0) { return; }
			var info = self.info(pane, e);
			if (!info.inPlot) {
				self.drag = { kind: 'scale', pane: pane, y: e.clientY, min: pane.scale.min, max: pane.scale.max };
				pane.scale.auto = false;
				e.preventDefault();
				return;
			}
			if (pane.kind === 'main') {
				for (var i = 0; i < self.mouseHandlers.length; i++) {
					if (self.mouseHandlers[i].down && self.mouseHandlers[i].down(info)) {
						self.drag = { kind: 'handler', handler: self.mouseHandlers[i], pane: pane };
						e.preventDefault();
						return;
					}
				}
			}
			self.drag = {
				kind: 'pan', pane: pane, x: e.clientX, y: e.clientY, right: self.view.right,
				min: pane.scale.min, max: pane.scale.max
			};
			e.preventDefault();
		});

		canvas.addEventListener('mousemove', function (e) {
			if (self.drag) { return; }
			var info = self.info(pane, e);
			self.cross = info.inPlot ? { index: info.index, y: info.y, pane: pane } : null;
			var cursor = !info.inPlot ? 'ns-resize'
				: ({ cross: 'crosshair', dot: 'none', arrow: 'default', eraser: 'default' })[self.cursorMode];
			if (pane.kind === 'main' && info.inPlot) {
				self.mouseHandlers.forEach(function (handler) {
					if (handler.move) { handler.move(info); }
					var wanted = handler.cursor ? handler.cursor(info) : null;
					if (wanted) { cursor = wanted; }
				});
			}
			canvas.style.cursor = cursor;
			self.draw();
		});

		canvas.addEventListener('mouseleave', function () {
			if (self.drag) { return; }
			self.cross = null;
			self.draw();
		});

		canvas.addEventListener('dblclick', function (e) {
			var info = self.info(pane, e);
			if (!info.inPlot) {
				pane.scale.auto = true;
				self.draw();
			}
		});
	};

	Chart.prototype.onDragMove = function (e) {
		var drag = this.drag;
		var pane = drag.pane;
		if (drag.kind === 'pan') {
			this.view.right = drag.right - (e.clientX - drag.x) / this.view.barW;
			this.clampView();
			if (!pane.scale.auto) {
				var perPx = (drag.max - drag.min) / pane.plotH;
				pane.scale.min = drag.min + (e.clientY - drag.y) * perPx;
				pane.scale.max = drag.max + (e.clientY - drag.y) * perPx;
			}
			var moved = this.info(pane, e);
			this.cross = { index: moved.index, y: moved.y, pane: pane };
		} else if (drag.kind === 'scale') {
			var factor = Math.exp((e.clientY - drag.y) * 0.005);
			var mid = (drag.max + drag.min) / 2;
			var half = (drag.max - drag.min) / 2 * factor;
			pane.scale.min = mid - half;
			pane.scale.max = mid + half;
		} else if (drag.kind === 'handler') {
			var info = this.info(pane, e);
			this.cross = { index: info.index, y: info.y, pane: pane };
			if (drag.handler.move) { drag.handler.move(info, true); }
		} else if (drag.kind === 'divider') {
			var box = this.el.getBoundingClientRect();
			var share = clamp(drag.share - (e.clientY - drag.y) / Math.max(1, box.height - TIME_H), MIN_PANE_SHARE, 0.5);
			this.heights[drag.pane.id] = share;
			this.applyHeights();
			this.resize();
			return;
		}
		this.draw();
	};

	Chart.prototype.onUp = function (e) {
		if (!this.drag) { return; }
		var drag = this.drag;
		this.drag = null;
		if (drag.kind === 'handler' && drag.handler.up) {
			drag.handler.up(this.info(drag.pane, e));
		}
		if (drag.kind === 'divider' && this.opts.onHeights) {
			this.opts.onHeights(this.heights);
		}
		this.draw();
	};

	Chart.prototype.bindDivider = function (divider, pane) {
		var self = this;
		divider.addEventListener('mousedown', function (e) {
			var box = self.el.getBoundingClientRect();
			self.drag = {
				kind: 'divider', pane: pane, y: e.clientY,
				share: pane.el.getBoundingClientRect().height / Math.max(1, box.height - TIME_H)
			};
			e.preventDefault();
		});
	};

	Chart.prototype.clampView = function () {
		var n = this.bars.length;
		var across = this.plotWidth() / this.view.barW;
		this.view.right = clamp(this.view.right, Math.min(4, n), n - 1 + Math.max(RIGHT_ROOM, across - 4));
	};

	JM.Chart = Chart;
	JM.AXIS_W = AXIS_W;
})(window);
