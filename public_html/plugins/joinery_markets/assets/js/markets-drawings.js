/**
 * Joinery Markets — what the member draws on the chart.
 *
 * The tools themselves (what each one is, how many clicks it takes, what it
 * draws) are markets-tools.js. This file is the engine every tool shares:
 * placing a drawing click by click (or by pressing and dragging out the
 * first two anchors), selecting it, dragging it or one of its handles,
 * styling it, undo and redo, and saving.
 *
 * A drawing is { id, symbol, kind, points, style }. Its kind is the tool's
 * key, except that the trendline, ray and extended line are all kind `line`
 * (they differ only in style.extend_left / extend_right) and the horizontal
 * line is kind `hline`, whose one anchor is a price alone. Every other anchor
 * is { t, p }: epoch seconds and a price. On the chart an anchor sits on the
 * bar that contains its time, and everything between and beyond anchors is
 * worked out by bar count, so drawings keep their shape across nights and
 * weekends.
 *
 * Board-wide switches the left toolbar sets: the magnet (weak: an anchor
 * near a bar's open, high, low or close jumps to it; strong: it always
 * does), stay in drawing mode (a tool stays armed after a drawing is
 * finished), lock all (drawings cannot be selected or moved), hide all, and
 * the eraser (a click removes the drawing under it).
 *
 * Most tools are placed click by click (or by pressing and dragging out the
 * first two anchors). The brushes record the mouse while it is dragged; the
 * path, polyline and ghost feed add a point a click until a double click or
 * Enter, and a click on a polyline's first point closes it.
 *
 * This file paints through the chart's layer hook and takes the price pane's
 * mouse first. It keeps nothing itself: every change is handed to the `save`
 * and `remove` functions it was given (markets-app.js posts them), and the
 * undo list lives only as long as the page.
 *
 * @version 2.4.0
 */
(function (root) {
	'use strict';

	var JM = root.JoineryMarkets = root.JoineryMarkets || {};
	var T = JM.tools;

	var HIT = 6;
	var HANDLE_HIT = 8;
	var DRAG_PLACE = 5;          // pixels a press must travel to count as dragging out a drawing
	var BRUSH_STEP = 3;          // pixels the mouse moves between the points a brush records
	var MAX_POINTS = 2000;       // the most points one drawing holds; the server keeps the same limit
	var SAME_SPOT = 5;           // pixels within which a click counts as on the point before (a double click)
	var WEAK_MAGNET = 30;        // pixels within which the weak magnet pulls
	var COLORS = ['#2962ff', '#1848cc', '#e53935', '#f08c00', '#2e9e5b', '#7e57c2', '#111827', '#8a93a3'];
	var DASHES = { solid: [], dash: [7, 5], dot: [2, 4] };

	// The tool a stored kind is drawn with.
	var BY_KIND = {};
	T.ORDER.forEach(function (key) {
		var tool = T.TOOLS[key];
		if (!BY_KIND[tool.kind]) { BY_KIND[tool.kind] = tool; }
	});

	function copy(value) { return JSON.parse(JSON.stringify(value)); }

	function toolOf(drawing) { return BY_KIND[drawing.kind] || T.TOOLS.trend; }

	/** A drawing's style with its tool's defaults under it. */
	function styleOf(drawing) {
		return Object.assign(copy(toolOf(drawing).defaults), drawing.style || {});
	}

	/**
	 * @param chart   JoineryMarkets.Chart
	 * @param options { save(drawing) -> Promise<drawing with id>, remove(id) -> Promise,
	 *                  onToolChange(toolKey|null), onError(err), onChange() }
	 */
	function Drawings(chart, options) {
		this.chart = chart;
		this.opts = options || {};
		this.list = [];
		this.symbol = null;
		this.tool = null;
		this.placing = null;     // { points: [...], down: {x, y} } while a drawing is being placed
		this.hover = null;       // the mouse, while over the price pane
		this.selected = null;
		this.grab = null;
		this.undoStack = [];
		this.redoStack = [];
		this.nextTemp = -1;
		this.popover = null;
		this.magnet = null;      // null | 'weak' | 'strong'
		this.stay = false;
		this.locked = false;
		this.hidden = false;
		this.eraser = false;
		// The measure tool, never saved: null, or { points: [start, end?] }
		// (armed: no points yet; one point: following the mouse; two: held
		// until the next click).
		this.measuring = null;

		var self = this;
		chart.addLayer(function (ctx) { self.paint(ctx); });
		chart.addMouseHandler({
			down: function (info) { return self.onDown(info); },
			move: function (info, dragging) { self.onMove(info, dragging); },
			up: function (info) { self.onUp(info); },
			cursor: function (info) { return self.cursorFor(info); }
		});
		if (chart.addTagSource) {
			chart.addTagSource(function () { return self.tags(); });
		}
	}

	Drawings.TOOLS = T.TOOLS;
	Drawings.COLORS = COLORS;

	// ------------------------------------------------------------------
	// Public
	// ------------------------------------------------------------------

	/** Show a symbol's drawings. The undo list starts over: it belongs to one chart. */
	Drawings.prototype.setDrawings = function (symbol, list) {
		this.symbol = symbol;
		this.list = (list || []).map(function (d) {
			return { id: d.id, symbol: d.symbol, kind: d.kind, points: copy(d.points), style: copy(d.style || {}) };
		});
		this.placing = null;
		this.undoStack = [];
		this.redoStack = [];
		this.select(null);
		this.chart.draw();
	};

	Drawings.prototype.setTool = function (key) {
		this.tool = T.TOOLS[key] ? key : null;
		this.placing = null;
		if (this.tool) { this.measuring = null; }
		if (this.tool) { this.select(null); this.eraser = false; }
		if (this.opts.onToolChange) { this.opts.onToolChange(this.tool); }
		this.chart.draw();
	};

	Drawings.prototype.setMagnet = function (mode) { this.magnet = mode === 'weak' || mode === 'strong' ? mode : null; };
	Drawings.prototype.setStay = function (on) { this.stay = !!on; };
	Drawings.prototype.setEraser = function (on) {
		this.eraser = !!on;
		if (on) { this.setTool(null); }
	};
	Drawings.prototype.setLocked = function (on) {
		this.locked = !!on;
		if (on) { this.select(null); this.chart.draw(); }
	};
	Drawings.prototype.setHidden = function (on) {
		this.hidden = !!on;
		if (on) { this.select(null); this.placing = null; }
		this.chart.draw();
	};

	/** Arm the measure tool (on) or put it away. Shift and a click on the chart starts one too. */
	Drawings.prototype.setMeasure = function (on) {
		if (on) { this.setTool(null); this.eraser = false; this.select(null); }
		this.measuring = on ? { points: [] } : null;
		if (this.opts.onToolChange) { this.opts.onToolChange(this.tool); }
		this.chart.draw();
	};

	/** Esc: drop the measure, the half-placed drawing and the tool, or the selection. */
	Drawings.prototype.cancel = function () {
		if (this.measuring) { this.setMeasure(false); return true; }
		if (this.placing || this.tool) { this.setTool(null); return true; }
		if (this.selected) { this.select(null); this.chart.draw(); return true; }
		return false;
	};

	/**
	 * A one-click tool dropped where the mouse is, as its keyboard shortcut
	 * does. Answers false when the mouse is not over the chart.
	 */
	Drawings.prototype.placeAtMouse = function (key) {
		var tool = T.TOOLS[key];
		if (!tool || tool.clicks !== 1 || !this.hover || this.hidden) { return false; }
		var info = this.snap(this.hover);
		this.create(key, [this.anchor(tool, info)]);
		return true;
	};

	Drawings.prototype.deleteSelected = function () {
		if (!this.selected) { return false; }
		var drawing = this.selected;
		this.select(null);
		this.erase(drawing);
		return true;
	};

	Drawings.prototype.erase = function (drawing) {
		this.removeLocal(drawing);
		this.record({ type: 'delete', drawing: drawing });
		this.persistDelete(drawing);
		this.chart.draw();
	};

	/** Remove every drawing on this chart, as one step undo puts back. */
	Drawings.prototype.removeAll = function () {
		if (!this.list.length) { return false; }
		var gone = this.list.slice();
		this.select(null);
		var self = this;
		gone.forEach(function (drawing) {
			self.removeLocal(drawing);
			self.persistDelete(drawing);
		});
		this.record({ type: 'batch', ops: gone.map(function (d) { return { type: 'delete', drawing: d }; }) });
		this.chart.draw();
		return true;
	};

	Drawings.prototype.count = function () { return this.list.length; };

	Drawings.prototype.undo = function () {
		var op = this.undoStack.pop();
		if (!op) { return false; }
		this.apply(op, true);
		this.redoStack.push(op);
		return true;
	};

	Drawings.prototype.redo = function () {
		var op = this.redoStack.pop();
		if (!op) { return false; }
		this.apply(op, false);
		this.undoStack.push(op);
		return true;
	};

	// ------------------------------------------------------------------
	// Changes and their undo
	// ------------------------------------------------------------------

	Drawings.prototype.record = function (op) {
		this.undoStack.push(op);
		if (this.undoStack.length > 100) { this.undoStack.shift(); }
		this.redoStack = [];
		if (this.opts.onChange) { this.opts.onChange(); }
	};

	/** Carry out an operation, or its opposite. */
	Drawings.prototype.apply = function (op, backwards) {
		var self = this;
		this.select(null);
		if (op.type === 'batch') {
			var ops = backwards ? op.ops.slice().reverse() : op.ops;
			ops.forEach(function (inner) { self.apply(inner, backwards); });
			return;
		}
		var drawing = op.drawing;
		if (op.type === 'update') {
			var state = backwards ? op.before : op.after;
			drawing.points = copy(state.points);
			drawing.style = copy(state.style);
			this.persist(drawing);
		} else if ((op.type === 'create') === backwards) {
			this.removeLocal(drawing);
			this.persistDelete(drawing);
		} else {
			// Putting a removed drawing back makes a new row; the same object
			// takes the new id, so older entries in the lists still point at it.
			drawing.id = this.nextTemp--;
			this.list.push(drawing);
			this.persist(drawing);
		}
		if (this.opts.onChange) { this.opts.onChange(); }
		this.chart.draw();
	};

	Drawings.prototype.removeLocal = function (drawing) {
		var at = this.list.indexOf(drawing);
		if (at >= 0) { this.list.splice(at, 1); }
	};

	/**
	 * Send a drawing to be saved. Saves of one drawing are chained, so a change
	 * made while its first save is still in flight goes out after the id has
	 * come back, as a change to that row and not a second row.
	 */
	Drawings.prototype.persist = function (drawing) {
		if (!this.opts.save) { return; }
		var self = this;
		drawing.saving = (drawing.saving || Promise.resolve()).then(function () {
			if (self.list.indexOf(drawing) < 0) { return null; }
			return self.opts.save({
				id: drawing.id > 0 ? drawing.id : null,
				symbol: drawing.symbol,
				kind: drawing.kind,
				points: drawing.points,
				style: drawing.style
			}).then(function (saved) {
				if (saved && saved.id) { drawing.id = saved.id; }
			});
		}).catch(function (err) {
			if (self.opts.onError) { self.opts.onError(err); }
		});
	};

	Drawings.prototype.persistDelete = function (drawing) {
		if (!this.opts.remove) { return; }
		var self = this;
		drawing.saving = (drawing.saving || Promise.resolve()).then(function () {
			if (!(drawing.id > 0)) { return null; }
			var id = drawing.id;
			drawing.id = self.nextTemp--;
			return self.opts.remove(id);
		}).catch(function (err) {
			if (self.opts.onError) { self.opts.onError(err); }
		});
	};

	// ------------------------------------------------------------------
	// Geometry
	// ------------------------------------------------------------------

	/** What tools are handed as `g`. */
	Drawings.prototype.geo = function () {
		var chart = this.chart;
		var pane = chart.mainPane();
		return {
			x: function (i) { return chart.xOfIndex(i); },
			y: function (p) { return chart.yOfPrice(p); },
			w: chart.plotWidth(),
			h: pane ? pane.h : 0,
			bars: chart.bars,
			barW: chart.view.barW,
			fmt: function (p) { return chart.formatPrice(p); },
			span: spanText
		};
	};

	/** What a tool's constrain() is handed. */
	Drawings.prototype.helper = function () {
		var chart = this.chart;
		return {
			indexOfTime: function (t) { return chart.indexOfTime(t); },
			timeOfIndex: function (i) { return chart.timeOfIndex(i); },
			bars: function () { return chart.bars; },
			barW: function () { return chart.view.barW; },
			priceSpan: function () { var s = chart.mainPane().scale; return Math.abs(s.max - s.min); },
			// The price one bar's width covers at the current zoom, for a square on screen.
			ppb: function () { return Math.abs(chart.priceOfY(0) - chart.priceOfY(chart.view.barW)); }
		};
	};

	/** The anchors on screen. */
	Drawings.prototype.anchors = function (points) {
		var chart = this.chart;
		return points.map(function (pt) {
			var i = pt.t ? chart.indexOfTime(pt.t) + (pt.f || 0) : 0;
			return { i: i, p: pt.p, t: pt.t || 0, x: chart.xOfIndex(i), y: chart.yOfPrice(pt.p) };
		});
	};

	/** What a drawing draws: { prims, handles, priceTag, timeTag }. */
	Drawings.prototype.shape = function (drawing, g) {
		var tool = toolOf(drawing);
		var P = this.anchors(drawing.points);
		if (P.length < (tool.anchors || 2)) { return { prims: [], handles: [] }; }
		var out = tool.build(P, styleOf(drawing), g || this.geo()) || { prims: [] };
		if (!out.handles) { out.handles = P.map(function (a) { return [a.x, a.y]; }); }
		return out;
	};

	function spanText(t1, t2) {
		var s = Math.abs((t2 || 0) - (t1 || 0));
		var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
		if (d) { return d + 'd' + (h ? ' ' + h + 'h' : ''); }
		if (h) { return h + 'h' + (m ? ' ' + m + 'm' : ''); }
		return m + 'm';
	}

	function distanceToSegment(px, py, a, b) {
		var dx = b[0] - a[0], dy = b[1] - a[1];
		var len2 = dx * dx + dy * dy;
		var t = len2 ? ((px - a[0]) * dx + (py - a[1]) * dy) / len2 : 0;
		t = t < 0 ? 0 : (t > 1 ? 1 : t);
		var cx = a[0] + t * dx, cy = a[1] + t * dy;
		return Math.sqrt((px - cx) * (px - cx) + (py - cy) * (py - cy));
	}

	function insidePolygon(px, py, pts) {
		var inside = false;
		for (var i = 0, j = pts.length - 1; i < pts.length; j = i++) {
			var xi = pts[i][0], yi = pts[i][1], xj = pts[j][0], yj = pts[j][1];
			if (((yi > py) !== (yj > py)) && (px < (xj - xi) * (py - yi) / ((yj - yi) || 1e-12) + xi)) { inside = !inside; }
		}
		return inside;
	}

	function angleWithin(a, a0, a1) {
		var two = Math.PI * 2;
		var span = a1 - a0;
		if (span >= two - 1e-9) { return true; }
		var rel = ((a - a0) % two + two) % two;
		return rel <= span;
	}

	/** Is (x, y) on this shape? */
	function onPrim(prim, x, y) {
		if (prim.nohit) { return false; }
		switch (prim.k) {
			case 'line': return distanceToSegment(x, y, prim.a, prim.b) <= HIT;
			case 'path': {
				// A wide stroke (the highlighter) is picked anywhere on its width.
				var reach = Math.max(HIT, (prim.width || 1) / 2);
				for (var i = 1; i < prim.pts.length; i++) {
					if (distanceToSegment(x, y, prim.pts[i - 1], prim.pts[i]) <= reach) { return true; }
				}
				return !!prim.closed && prim.pts.length > 2 && distanceToSegment(x, y, prim.pts[prim.pts.length - 1], prim.pts[0]) <= reach;
			}
			case 'ellipse': {
				if (!prim.rx || !prim.ry) { return false; }
				// Into the ellipse's own frame, undoing its turn.
				var c = Math.cos(-(prim.rot || 0)), sn = Math.sin(-(prim.rot || 0));
				var lx = (x - prim.cx) * c - (y - prim.cy) * sn, ly = (x - prim.cx) * sn + (y - prim.cy) * c;
				var nx = lx / prim.rx, ny = ly / prim.ry;
				var d = Math.sqrt(nx * nx + ny * ny);
				var ang = Math.atan2(ly, lx);
				if (prim.fillAlpha > 0 && d <= 1 && angleWithin(ang, prim.a0, prim.a1)) { return true; }
				var px = Math.abs(d - 1) * Math.min(prim.rx, prim.ry);
				return px <= HIT && angleWithin(ang, prim.a0, prim.a1);
			}
			case 'fill': return prim.alpha > 0 && insidePolygon(x, y, prim.pts);
			case 'sector': {
				var r = Math.sqrt((x - prim.cx) * (x - prim.cx) + (y - prim.cy) * (y - prim.cy));
				return prim.alpha > 0 && r >= prim.r0 && r <= prim.r1 && angleWithin(Math.atan2(y - prim.cy, x - prim.cx), prim.a0, prim.a1);
			}
			case 'box': return !!prim.rect && x >= prim.rect[0] && x <= prim.rect[0] + prim.rect[2] && y >= prim.rect[1] && y <= prim.rect[1] + prim.rect[3];
		}
		return false;
	}

	/** What is under the mouse: { drawing, handle: k|null } or null. The selected drawing wins. */
	Drawings.prototype.hit = function (x, y) {
		if (this.hidden) { return null; }
		var order = this.list.slice().reverse();
		if (this.selected && order.indexOf(this.selected) >= 0) {
			order.splice(order.indexOf(this.selected), 1);
			order.unshift(this.selected);
		}
		var g = this.geo();
		for (var n = 0; n < order.length; n++) {
			var shape = this.shape(order[n], g);
			for (var k = 0; k < shape.handles.length; k++) {
				var h = shape.handles[k];
				if (Math.abs(h[0] - x) <= HANDLE_HIT && Math.abs(h[1] - y) <= HANDLE_HIT) {
					return { drawing: order[n], handle: k };
				}
			}
			// Strokes first: a click on a line beats a click on the fill behind another.
			for (k = 0; k < shape.prims.length; k++) {
				if (shape.prims[k].k !== 'fill' && shape.prims[k].k !== 'sector' && onPrim(shape.prims[k], x, y)) {
					return { drawing: order[n], handle: null };
				}
			}
		}
		for (n = 0; n < order.length; n++) {
			var prims = this.shape(order[n], g).prims;
			for (k = 0; k < prims.length; k++) {
				if ((prims[k].k === 'fill' || prims[k].k === 'sector') && onPrim(prims[k], x, y)) {
					return { drawing: order[n], handle: null };
				}
			}
		}
		return null;
	};

	// ------------------------------------------------------------------
	// Mouse
	// ------------------------------------------------------------------

	/** The mouse, pulled to a bar's open, high, low or close when the magnet is on. */
	Drawings.prototype.snap = function (info) {
		if (!this.magnet) { return info; }
		var chart = this.chart;
		var bar = chart.bars[Math.round(info.index)];
		if (!bar) { return info; }
		var best = null, bestPx = Infinity;
		for (var k = 1; k <= 4; k++) {
			var px = Math.abs(chart.yOfPrice(bar[k]) - info.y);
			if (px < bestPx) { bestPx = px; best = bar[k]; }
		}
		if (this.magnet === 'weak' && bestPx > WEAK_MAGNET) { return info; }
		return Object.assign({}, info, { price: best, y: chart.yOfPrice(best) });
	};

	/** The anchor a tool stores for a mouse position. */
	Drawings.prototype.anchor = function (tool, info) {
		return tool.priceOnly ? { p: info.price } : { t: info.time, p: info.price };
	};

	/** A brush point: the mouse exactly, with where it sits within its bar. */
	Drawings.prototype.fineAnchor = function (info) {
		var f = Math.round((this.chart.indexOfX(info.x) - info.index) * 1000) / 1000;
		var out = { t: info.time, p: info.price };
		if (f) { out.f = Math.max(-0.5, Math.min(0.5, f)); }
		return out;
	};

	/** Enter: finish a drawing placed click by click (path, polyline, ghost feed). */
	Drawings.prototype.finish = function () {
		var tool = this.tool && T.TOOLS[this.tool];
		if (!tool || tool.many !== 'click' || !this.placing || this.placing.points.length < 2) { return false; }
		this.finishPlacing();
		this.chart.draw();
		return true;
	};

	Drawings.prototype.cursorFor = function (info) {
		if (this.tool) { return null; }
		var hit = this.locked && !this.eraser ? null : this.hit(info.x, info.y);
		if (this.eraser) { return hit ? 'pointer' : null; }
		if (!hit) { return null; }
		return hit.handle !== null ? 'grab' : 'move';
	};

	Drawings.prototype.onDown = function (info) {
		if (this.measuring || (!this.tool && info.event && info.event.shiftKey)) {
			return this.measureDown(info);
		}
		if (this.hidden) { return false; }
		if (this.tool) {
			var tool = T.TOOLS[this.tool];
			if (tool.many === 'drag') {
				this.placing = { points: [this.fineAnchor(info)], last: [info.x, info.y], drag: true };
				this.hover = info;
				this.chart.draw();
				return true;
			}
			var at = this.snap(info);
			if (tool.many === 'click' && this.placing && this.manyClick(tool, info)) { return true; }
			if (!this.placing) {
				this.placing = { points: [this.anchor(tool, at)], down: { x: info.x, y: info.y } };
			} else {
				this.placing.points.push(this.anchor(tool, at));
				this.placing.down = { x: info.x, y: info.y };
			}
			this.hover = at;
			if (this.placing.points.length >= Math.min(tool.clicks, MAX_POINTS)) { this.finishPlacing(); }
			this.chart.draw();
			return true;
		}
		if (this.eraser) {
			var gone = this.hit(info.x, info.y);
			if (gone) { this.erase(gone.drawing); return true; }
			return false;
		}
		if (this.locked) { return false; }
		var hit = this.hit(info.x, info.y);
		if (!hit) {
			if (this.selected) { this.select(null); this.chart.draw(); }
			return false;
		}
		this.select(hit.drawing);
		this.grab = {
			drawing: hit.drawing,
			handle: hit.handle,
			index: info.index,
			price: info.price,
			before: { points: copy(hit.drawing.points), style: copy(hit.drawing.style) },
			startIndexes: hit.drawing.points.map(function (p) { return p.t ? this.chart.indexOfTime(p.t) : null; }, this),
			moved: false
		};
		this.hidePopover();
		this.chart.draw();
		return true;
	};

	/** A click while measuring: start it, hold it, or (once held) put it away. */
	Drawings.prototype.measureDown = function (info) {
		var m = this.measuring;
		var at = { t: info.time, p: this.snap(info).price };
		if (!m || m.points.length === 0) {
			this.measuring = { points: [at], down: { x: info.x, y: info.y } };
			this.select(null);
		} else if (m.points.length === 1) {
			m.points.push(at);
		} else {
			this.setMeasure(false);
			return true;
		}
		if (this.opts.onToolChange) { this.opts.onToolChange(this.tool); }
		this.chart.draw();
		return true;
	};

	/**
	 * A click while placing a path or polyline that finishes it: on the point
	 * before (the second click of a double click), or, for a polyline, on its
	 * first point, which closes it. Answers whether the click was used.
	 */
	Drawings.prototype.manyClick = function (tool, info) {
		var shown = this.anchors(this.placing.points);
		var last = shown[shown.length - 1], first = shown[0];
		var near = function (a, d) { return Math.abs(a.x - info.x) <= d && Math.abs(a.y - info.y) <= d; };
		if (tool.closable && shown.length >= 3 && near(first, HANDLE_HIT)) {
			this.finishPlacing({ closed: true });
		} else if (near(last, SAME_SPOT)) {
			// A double click on the first point places nothing more; on a later one it finishes.
			if (shown.length >= 2) { this.finishPlacing(); }
		} else {
			return false;
		}
		this.chart.draw();
		return true;
	};

	Drawings.prototype.finishPlacing = function (extraStyle) {
		var key = this.tool;
		var points = this.placing.points;
		this.placing = null;
		this.create(key, points, extraStyle);
		if (!this.stay) { this.setTool(null); }
	};

	Drawings.prototype.onMove = function (info, dragging) {
		this.hover = info;
		if (this.measuring) { return; }
		if (this.tool) {
			var p = this.placing;
			if (p && p.drag) {
				// A brush records the mouse every few pixels while the button is down.
				if (dragging && Math.abs(info.x - p.last[0]) + Math.abs(info.y - p.last[1]) >= BRUSH_STEP && p.points.length < MAX_POINTS) {
					p.points.push(this.fineAnchor(info));
					p.last = [info.x, info.y];
					this.chart.draw();
				}
				return;
			}
			this.hover = this.snap(info);
			return;
		}
		if (!dragging || !this.grab) { return; }
		var g = this.grab;
		var d = g.drawing;
		var tool = toolOf(d);
		var dPrice = info.price - g.price;
		var dIndex = info.index - g.index;
		if (!dPrice && !dIndex) { return; }
		g.moved = true;
		if (g.handle !== null) {
			var at = this.snap(info);
			var point = this.anchor(tool, at);
			var points = copy(g.before.points);
			if (tool.dragHandle) {
				tool.dragHandle(points, g.handle, point, this.helper());
			} else if (g.handle < points.length) {
				points[g.handle] = point;
			}
			if (tool.constrain) { tool.constrain(points, d.style, this.helper()); }
			d.points = points;
		} else {
			var chart = this.chart;
			d.points = g.before.points.map(function (p, k) {
				var moved = { p: p.p + dPrice };
				if (p.t) { moved.t = chart.timeOfIndex(g.startIndexes[k] + dIndex); }
				if (p.f) { moved.f = p.f; }
				return moved;
			});
		}
	};

	Drawings.prototype.onUp = function (info) {
		var m = this.measuring;
		if (m) {
			// Pressing, dragging and letting go measures in one stroke.
			if (m.points.length === 1 && m.down && info && Math.abs(info.x - m.down.x) + Math.abs(info.y - m.down.y) > DRAG_PLACE) {
				m.points.push({ t: info.time, p: this.snap(info).price });
			}
			m.down = null;
			this.chart.draw();
			return;
		}
		if (this.tool && this.placing && this.placing.drag) {
			// Letting go ends a brush stroke; a click without a drag draws nothing.
			if (info) { this.onMove(info, true); }
			if (this.placing.points.length >= 2) { this.finishPlacing(); } else { this.placing = null; }
			this.chart.draw();
			return;
		}
		if (this.tool && this.placing && info) {
			// Pressing, dragging and letting go places the next anchor where the mouse was let go.
			var down = this.placing.down;
			var tool = T.TOOLS[this.tool];
			if (down && Math.abs(info.x - down.x) + Math.abs(info.y - down.y) > DRAG_PLACE) {
				this.placing.points.push(this.anchor(tool, this.snap(info)));
				this.placing.down = null;
				if (this.placing.points.length >= Math.min(tool.clicks, MAX_POINTS)) { this.finishPlacing(); }
			}
			this.chart.draw();
			return;
		}
		var g = this.grab;
		this.grab = null;
		if (!g) { return; }
		if (g.moved) {
			this.record({
				type: 'update', drawing: g.drawing, before: g.before,
				after: { points: copy(g.drawing.points), style: copy(g.drawing.style) }
			});
			this.persist(g.drawing);
		}
		if (this.selected === g.drawing) { this.showPopover(); }
	};

	Drawings.prototype.create = function (key, points, extraStyle) {
		var tool = T.TOOLS[key];
		var style = Object.assign({ color: tool.defaults.color, width: 1, dash: 'solid' }, copy(tool.defaults), extraStyle || {});
		points = copy(points);
		if (tool.expand) { points = tool.expand(points, style, this.helper()); }
		if (tool.constrain) { tool.constrain(points, style, this.helper()); }
		var drawing = { id: this.nextTemp--, symbol: this.symbol, kind: tool.kind, points: points, style: style };
		this.list.push(drawing);
		this.record({ type: 'create', drawing: drawing });
		this.persist(drawing);
		if (!this.stay) {
			this.select(drawing);
			this.showPopover();
		}
		this.chart.draw();
	};

	// ------------------------------------------------------------------
	// Painting
	// ------------------------------------------------------------------

	/**
	 * Paint one shape. Its alpha multiplies whatever the canvas already has
	 * (the armed tool's preview is drawn faded), and everything it sets is put
	 * back afterwards.
	 */
	function paintPrim(ctx, prim, chart) {
		ctx.save();
		paintPrimRaw(ctx, prim, chart);
		ctx.restore();
	}

	function paintPrimRaw(ctx, prim, chart) {
		var base = ctx.globalAlpha;
		switch (prim.k) {
			case 'fill':
				if (!(prim.alpha > 0) || prim.pts.length < 3) { return; }
				ctx.globalAlpha = base * prim.alpha;
				ctx.fillStyle = prim.color;
				ctx.beginPath();
				ctx.moveTo(prim.pts[0][0], prim.pts[0][1]);
				for (var i = 1; i < prim.pts.length; i++) { ctx.lineTo(prim.pts[i][0], prim.pts[i][1]); }
				ctx.closePath();
				ctx.fill();
				return;
			case 'sector':
				if (!(prim.alpha > 0)) { return; }
				ctx.globalAlpha = base * prim.alpha;
				ctx.fillStyle = prim.color;
				ctx.beginPath();
				ctx.arc(prim.cx, prim.cy, prim.r1, prim.a0, prim.a1);
				ctx.arc(prim.cx, prim.cy, prim.r0, prim.a1, prim.a0, true);
				ctx.closePath();
				ctx.fill();
				return;
			case 'line':
			case 'path':
			case 'ellipse':
				ctx.strokeStyle = prim.color;
				ctx.lineWidth = prim.width || 1;
				ctx.setLineDash(DASHES[prim.dash] || []);
				if (prim.alpha > 0) { ctx.globalAlpha = base * prim.alpha; }
				if (prim.round) { ctx.lineCap = 'round'; ctx.lineJoin = 'round'; }
				ctx.beginPath();
				if (prim.k === 'line') {
					var flat = prim.a[1] === prim.b[1], upright = prim.a[0] === prim.b[0];
					ctx.moveTo(upright ? Math.round(prim.a[0]) + 0.5 : prim.a[0], flat ? Math.round(prim.a[1]) + 0.5 : prim.a[1]);
					ctx.lineTo(upright ? Math.round(prim.b[0]) + 0.5 : prim.b[0], flat ? Math.round(prim.b[1]) + 0.5 : prim.b[1]);
				} else if (prim.k === 'path') {
					if (!prim.pts.length) { return; }
					var q = prim.pts;
					ctx.moveTo(q[0][0], q[0][1]);
					if (prim.smooth && q.length > 2) {
						// Curved through the middles between points, the points pulling it.
						for (var k = 1; k < q.length - 1; k++) {
							ctx.quadraticCurveTo(q[k][0], q[k][1], (q[k][0] + q[k + 1][0]) / 2, (q[k][1] + q[k + 1][1]) / 2);
						}
						ctx.lineTo(q[q.length - 1][0], q[q.length - 1][1]);
					} else {
						for (k = 1; k < q.length; k++) { ctx.lineTo(q[k][0], q[k][1]); }
					}
					if (prim.closed) { ctx.closePath(); }
				} else {
					if (!(prim.rx > 0) || !(prim.ry > 0)) { return; }
					ctx.ellipse(prim.cx, prim.cy, prim.rx, prim.ry, prim.rot || 0, prim.a0, prim.a1);
					if (prim.fillAlpha > 0) {
						ctx.globalAlpha = base * prim.fillAlpha;
						ctx.fillStyle = prim.color;
						ctx.fill();
						ctx.globalAlpha = base;
					}
				}
				ctx.stroke();
				return;
			case 'text':
				ctx.fillStyle = prim.color;
				ctx.font = chart.colors.font;
				ctx.textAlign = prim.align || 'left';
				ctx.textBaseline = prim.base || 'bottom';
				ctx.fillText(prim.text, prim.x, prim.y);
				return;
			case 'box': {
				ctx.font = chart.colors.font;
				var widths = prim.lines.map(function (l) { return ctx.measureText(l).width; });
				var w = Math.max.apply(null, widths) + 16, h = prim.lines.length * 16 + 8;
				// Kept inside the plot, so a label near an edge is not cut off by the axis.
				var x = Math.max(2, Math.min(prim.center ? prim.x - w / 2 : prim.x, chart.plotWidth() - w - 4));
				var y = prim.anchor === 'bottom' ? prim.y - h : prim.anchor === 'middle' ? prim.y - h / 2 : prim.y;
				prim.rect = [x, y, w, h];
				ctx.fillStyle = prim.bg || 'rgba(255,255,255,0.92)';
				ctx.fillRect(x, y, w, h);
				if (!prim.bg) {
					ctx.strokeStyle = prim.color;
					ctx.strokeRect(Math.round(x) + 0.5, Math.round(y) + 0.5, w, h);
				}
				ctx.fillStyle = prim.fg || '#1f2937';
				ctx.textAlign = 'left';
				ctx.textBaseline = 'top';
				prim.lines.forEach(function (l, n) { ctx.fillText(l, x + 8, y + 6 + n * 16); });
				return;
			}
		}
	}

	function paintHandle(ctx, point, color) {
		ctx.fillStyle = '#ffffff';
		ctx.strokeStyle = color;
		ctx.lineWidth = 2;
		ctx.beginPath();
		ctx.arc(point[0], point[1], 5, 0, Math.PI * 2);
		ctx.fill();
		ctx.stroke();
		ctx.lineWidth = 1;
	}

	Drawings.prototype.paint = function (ctx) {
		if (this.hidden) { return; }
		var chart = this.chart;
		var self = this;
		var g = this.geo();
		var paintShape = function (shape) {
			// Fills under strokes, text on top.
			shape.prims.forEach(function (p) { if (p.k === 'fill' || p.k === 'sector') { paintPrim(ctx, p, chart); } });
			shape.prims.forEach(function (p) { if (p.k !== 'fill' && p.k !== 'sector' && p.k !== 'text' && p.k !== 'box') { paintPrim(ctx, p, chart); } });
			shape.prims.forEach(function (p) { if (p.k === 'text' || p.k === 'box') { paintPrim(ctx, p, chart); } });
		};
		this.list.forEach(function (drawing) {
			var shape = self.shape(drawing, g);
			paintShape(shape);
			if (drawing === self.selected) {
				var color = styleOf(drawing).color;
				shape.handles.forEach(function (h) { paintHandle(ctx, h, color); });
			}
		});

		// The measure: from its start to its end, or to the mouse until it has one.
		var m = this.measuring;
		if (m && m.points.length && (m.points.length > 1 || this.hover)) {
			var ends = m.points.length > 1 ? m.points : [m.points[0], { t: this.hover.time, p: this.snap(this.hover).price }];
			paintShape(T.measure(this.anchors(ends), {}, g));
		}

		// What the armed tool would draw if the next click landed here.
		if (this.tool && this.hover) {
			var tool = T.TOOLS[this.tool];
			var pts = this.placing ? this.placing.points.slice() : [];
			var next = this.anchor(tool, this.hover);
			// A brush shows its stroke so far; a path or polyline runs on to the mouse.
			if (tool.many !== 'drag') { pts.push(next); }
			while (!tool.many && pts.length < tool.clicks) { pts.push(next); }
			if (tool.expand) { pts = tool.expand(pts, tool.defaults, this.helper()); }
			var preview = { kind: tool.kind, points: pts, style: copy(tool.defaults) };
			if (tool.constrain) { tool.constrain(preview.points, preview.style, this.helper()); }
			ctx.globalAlpha = 0.75;
			var shape = this.shape(preview, g);
			paintShape(shape);
			ctx.globalAlpha = 1;
			if (!tool.many || tool.many === 'click') {
				(this.placing ? this.anchors(this.placing.points) : []).forEach(function (a) { paintHandle(ctx, [a.x, a.y], tool.defaults.color); });
			}
		}
	};

	/** Price and time marks for the chart's axes, for the selected drawing and lines that mark one value. */
	Drawings.prototype.tags = function () {
		var out = { prices: [], times: [] };
		if (this.hidden) { return out; }
		var self = this;
		var g = this.geo();
		this.list.forEach(function (drawing) {
			var shape = self.shape(drawing, g);
			var color = styleOf(drawing).color;
			if (shape.priceTag !== undefined) { out.prices.push({ value: shape.priceTag, color: color }); }
			if (shape.timeTag) { out.times.push({ t: shape.timeTag, color: color }); }
			if (drawing === self.selected && shape.priceTag === undefined && shape.timeTag === undefined) {
				drawing.points.forEach(function (p) {
					out.prices.push({ value: p.p, color: color });
					if (p.t) { out.times.push({ t: p.t, color: color }); }
				});
			}
		});
		return out;
	};

	// ------------------------------------------------------------------
	// The style bar and the settings dialog
	// ------------------------------------------------------------------

	Drawings.prototype.select = function (drawing) {
		this.selected = drawing;
		if (!drawing) { this.hidePopover(); }
	};

	Drawings.prototype.hidePopover = function () {
		if (this.popover && this.popover.parentNode) { this.popover.parentNode.removeChild(this.popover); }
		this.popover = null;
	};

	/** Change the selected drawing's style, as one undoable step. */
	Drawings.prototype.restyle = function (change, drawing) {
		drawing = drawing || this.selected;
		if (!drawing) { return; }
		var before = { points: copy(drawing.points), style: copy(drawing.style) };
		Object.assign(drawing.style, change);
		if (drawing.style.text === '') { delete drawing.style.text; }
		var tool = toolOf(drawing);
		if (tool.constrain) { tool.constrain(drawing.points, drawing.style, this.helper()); }
		this.record({ type: 'update', drawing: drawing, before: before, after: { points: copy(drawing.points), style: copy(drawing.style) } });
		this.persist(drawing);
		this.chart.draw();
	};

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) { node.className = cls; }
		if (text !== undefined) { node.textContent = text; }
		return node;
	}

	Drawings.prototype.showPopover = function () {
		this.hidePopover();
		var drawing = this.selected;
		if (!drawing) { return; }
		var self = this;
		var tool = toolOf(drawing);
		var style = styleOf(drawing);
		var box = el('div', 'jy-markets-popover');
		box.setAttribute('role', 'toolbar');
		box.setAttribute('aria-label', tool.label + ' style');
		box.appendChild(el('span', 'jy-markets-popover-name', drawing.kind === 'line' ? lineName(style) : tool.label));

		var swatches = el('span', 'jy-markets-swatches');
		COLORS.forEach(function (color) {
			var b = el('button', 'jy-markets-swatch' + (style.color === color ? ' is-on' : ''));
			b.type = 'button';
			b.style.background = color;
			b.title = 'Colour ' + color;
			b.setAttribute('aria-label', 'Colour ' + color);
			b.addEventListener('click', function () { self.restyle({ color: color }); self.showPopover(); });
			swatches.appendChild(b);
		});
		box.appendChild(swatches);

		var select = function (label, options, current, onChange) {
			var s = el('select');
			s.title = label;
			s.setAttribute('aria-label', label);
			Object.keys(options).forEach(function (value) {
				var o = el('option', null, options[value]);
				o.value = value;
				if (String(current) === value) { o.selected = true; }
				s.appendChild(o);
			});
			s.addEventListener('change', function () { onChange(s.value); });
			box.appendChild(s);
		};
		var widths = {};
		(tool.widths || [1, 2, 3, 4]).forEach(function (w) { widths[w] = w + ' px'; });
		select('Width', widths, style.width || 1,
			function (v) { self.restyle({ width: parseInt(v, 10) }); });
		select('Style', { solid: 'Solid', dash: 'Dashed', dot: 'Dotted' }, style.dash || 'solid',
			function (v) { self.restyle({ dash: v }); });

		if (tool.settings && tool.settings.length) {
			var gear = el('button', 'jy-markets-popover-btn', 'Settings…');
			gear.type = 'button';
			gear.addEventListener('click', function () { self.openSettings(drawing); });
			box.appendChild(gear);
		}

		var del = el('button', 'jy-markets-popover-delete', 'Delete');
		del.type = 'button';
		del.addEventListener('click', function () { self.deleteSelected(); });
		box.appendChild(del);

		this.chart.mainPane().el.appendChild(box);
		this.popover = box;
	};

	function lineName(style) {
		if (style.extend_left && style.extend_right) { return 'Extended line'; }
		if (style.extend_right || style.extend_left) { return 'Ray'; }
		return 'Trendline';
	}

	var ON_UNLESS_OFF = { fill: true, mid: true, labels: true, prices: true, grid: true, fans: true, arcs: true };

	var CHECKS = {
		fill: 'Background',
		mid: 'Middle line',
		reverse: 'Reverse',
		labels: 'Level labels',
		prices: 'Prices',
		grid: 'Grid',
		fans: 'Fans',
		arcs: 'Arcs',
		full: 'Full circles',
		mirror: 'Mirrored',
		flip: 'Flipped'
	};

	/** The settings dialog: every setting the tool lists, saved as one undoable change. */
	Drawings.prototype.openSettings = function (drawing) {
		var self = this;
		var tool = toolOf(drawing);
		var style = styleOf(drawing);
		var read = [];
		var dialog = el('dialog', 'jy-markets-dialog jy-markets-drawing-dialog');
		dialog.appendChild(el('h2', null, drawing.kind === 'line' ? lineName(style) : tool.label));

		var check = function (key, label) {
			var row = el('label', 'jy-markets-field is-check');
			var input = el('input');
			input.type = 'checkbox';
			// Switches a tool draws unless told not to read as on when unset.
			input.checked = ON_UNLESS_OFF[key] ? style[key] !== false : !!style[key];
			row.appendChild(input);
			row.appendChild(document.createTextNode(' ' + label));
			dialog.appendChild(row);
			read.push(function (out) { out[key] = input.checked; });
		};

		var levelTable = function (key, title) {
			dialog.appendChild(el('h3', null, title));
			var table = el('div', 'jy-markets-levels');
			var rows = [];
			var addRow = function (l) {
				var row = el('div', 'jy-markets-level');
				var on = el('input');
				on.type = 'checkbox';
				on.checked = !!l.on;
				on.setAttribute('aria-label', 'Show this level');
				var value = el('input');
				value.type = 'number';
				value.step = 'any';
				value.value = String(l.v);
				value.setAttribute('aria-label', 'Level');
				var color = el('input');
				color.type = 'color';
				color.value = /^#[0-9a-fA-F]{6}$/.test(l.c) ? l.c : '#787b86';
				color.setAttribute('aria-label', 'Level colour');
				row.appendChild(on);
				row.appendChild(value);
				row.appendChild(color);
				table.appendChild(row);
				rows.push({ on: on, value: value, color: color });
			};
			(style[key] || []).forEach(addRow);
			dialog.appendChild(table);
			read.push(function (out) {
				out[key] = rows.map(function (r) {
					return { v: parseFloat(r.value.value), on: r.on.checked, c: r.color.value };
				}).filter(function (l) { return isFinite(l.v); });
			});
		};

		(tool.settings || []).forEach(function (setting) {
			if (setting === 'extend') {
				check('extend_left', 'Extend left');
				check('extend_right', 'Extend right');
			} else if (setting === 'text') {
				var row = el('label', 'jy-markets-field');
				row.appendChild(document.createTextNode('Text'));
				var input = el('input');
				input.type = 'text';
				input.maxLength = 80;
				input.value = style.text || '';
				row.appendChild(input);
				dialog.appendChild(row);
				read.push(function (out) { out.text = input.value.trim(); });
			} else if (setting === 'deviation') {
				['upper', 'lower'].forEach(function (key) {
					var r = el('label', 'jy-markets-field');
					r.appendChild(document.createTextNode(key === 'upper' ? 'Upper deviation' : 'Lower deviation'));
					var n = el('input');
					n.type = 'number';
					n.step = '0.1';
					n.min = '0';
					n.max = '10';
					n.value = String(style[key]);
					r.appendChild(n);
					dialog.appendChild(r);
					read.push(function (out) {
						var v = parseFloat(n.value);
						if (isFinite(v)) { out[key] = Math.max(0, Math.min(10, v)); }
					});
				});
			} else if (setting === 'levels') {
				levelTable('levels', tool.settings.indexOf('tlevels') >= 0 ? (drawing.kind === 'gannsquare' || drawing.kind === 'gannfixed' ? 'Grid levels' : 'Price levels') : 'Levels');
			} else if (setting === 'tlevels') {
				levelTable('tlevels', drawing.kind === 'gannsquare' || drawing.kind === 'gannfixed' ? 'Fans (price per time against 1x1)' : 'Time levels');
			} else if (setting && setting.pick) {
				var prow = el('label', 'jy-markets-field');
				prow.appendChild(document.createTextNode(setting.label));
				var sel = el('select');
				setting.options.forEach(function (o) {
					var opt = el('option');
					opt.value = o[0];
					opt.textContent = o[1];
					sel.appendChild(opt);
				});
				sel.value = String(style[setting.pick]);
				prow.appendChild(sel);
				dialog.appendChild(prow);
				read.push(function (out) { out[setting.pick] = sel.value; });
			} else if (setting && setting.num) {
				var nrow = el('label', 'jy-markets-field');
				nrow.appendChild(document.createTextNode(setting.label));
				var num = el('input');
				num.type = 'number';
				num.step = setting.step ? String(setting.step) : 'any';
				if (setting.min !== undefined) { num.min = String(setting.min); }
				if (setting.max !== undefined) { num.max = String(setting.max); }
				num.value = String(style[setting.num]);
				nrow.appendChild(num);
				dialog.appendChild(nrow);
				read.push(function (out) {
					var v = parseFloat(num.value);
					if (!isFinite(v)) { return; }
					if (setting.min !== undefined) { v = Math.max(setting.min, v); }
					if (setting.max !== undefined) { v = Math.min(setting.max, v); }
					out[setting.num] = setting.step === 1 ? Math.round(v) : v;
				});
			} else if (CHECKS[setting]) {
				check(setting, CHECKS[setting]);
			}
		});

		var actions = el('div', 'jy-markets-dialog-actions');
		var btn = function (text, cls, fn) {
			var b = el('button', 'jy-markets-btn' + (cls ? ' ' + cls : ''), text);
			b.type = 'button';
			b.addEventListener('click', fn);
			actions.appendChild(b);
		};
		btn('Defaults', '', function () {
			// Back to the tool's own settings; colour, width and dash stay as they are.
			var before = { points: copy(drawing.points), style: copy(drawing.style) };
			var kept = { color: drawing.style.color, width: drawing.style.width, dash: drawing.style.dash, ratio: drawing.style.ratio };
			drawing.style = copy(tool.defaults);
			Object.keys(kept).forEach(function (k) { if (kept[k] !== undefined) { drawing.style[k] = kept[k]; } });
			self.record({ type: 'update', drawing: drawing, before: before, after: { points: copy(drawing.points), style: copy(drawing.style) } });
			self.persist(drawing);
			self.chart.draw();
			dialog.close();
		});
		btn('Cancel', '', function () { dialog.close(); });
		btn('Save', 'is-on', function () {
			var change = {};
			read.forEach(function (fn) { fn(change); });
			self.restyle(change, drawing);
			dialog.close();
		});
		dialog.appendChild(actions);
		dialog.addEventListener('close', function () { dialog.remove(); });
		var host = this.chart.el.closest('.jy-markets') || document.body;
		host.appendChild(dialog);
		dialog.showModal();
	};

	JM.Drawings = Drawings;
})(window);
