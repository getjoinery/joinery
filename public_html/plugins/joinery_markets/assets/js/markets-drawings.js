/**
 * Joinery Markets — lines the member draws.
 *
 * Two kinds of drawing cover the four tools:
 *
 *   hline  one anchor, a price                 Horizontal line
 *   line   two anchors, each a time and price  Trend line (no extension),
 *                                              Ray (extended right),
 *                                              Extended line (both ways)
 *
 * An anchor's time is epoch seconds. On the chart it sits on the bar that
 * contains it, and a line's price between and beyond its anchors is read by
 * bar count, not clock time, so it stays straight on a time axis that skips
 * nights and weekends.
 *
 * This file paints through the chart's layer hook and takes the price pane's
 * mouse first. It keeps nothing itself: every change is handed to the `save`
 * and `remove` functions it was given (markets-app.js posts them), and the
 * undo list lives only as long as the page.
 *
 * @version 1.0.0
 */
(function (root) {
	'use strict';

	var JM = root.JoineryMarkets = root.JoineryMarkets || {};
	var M = JM.math;

	var HIT = 6;
	var COLORS = ['#2962ff', '#1848cc', '#e53935', '#f08c00', '#2e9e5b', '#7e57c2', '#111827', '#8a93a3'];
	var DASHES = { solid: [], dash: [7, 5], dot: [2, 4] };

	var TOOLS = {
		hline:    { kind: 'hline', label: 'Horizontal line', style: {} },
		ray:      { kind: 'line', label: 'Ray', style: { extend_right: true } },
		trend:    { kind: 'line', label: 'Trend line', style: {} },
		extended: { kind: 'line', label: 'Extended line', style: { extend_left: true, extend_right: true } }
	};

	function copy(value) { return JSON.parse(JSON.stringify(value)); }

	/**
	 * @param chart   JoineryMarkets.Chart
	 * @param options { save(drawing) -> Promise<drawing with id>, remove(id) -> Promise,
	 *                  onToolChange(toolKey|null), onError(err) }
	 */
	function Drawings(chart, options) {
		this.chart = chart;
		this.opts = options || {};
		this.list = [];
		this.symbol = null;
		this.tool = null;
		this.pending = null;     // the first anchor of a line being placed
		this.hover = null;       // { x, y, index, price } while a tool is armed
		this.selected = null;    // a drawing object from this.list
		this.grab = null;        // what the mouse is dragging
		this.undoStack = [];
		this.redoStack = [];
		this.nextTemp = -1;
		this.popover = null;

		var self = this;
		chart.addLayer(function (ctx) { self.paint(ctx); });
		chart.addMouseHandler({
			down: function (info) { return self.onDown(info); },
			move: function (info, dragging) { self.onMove(info, dragging); },
			up: function (info) { self.onUp(info); },
			cursor: function (info) { return self.cursorFor(info); }
		});
	}

	Drawings.TOOLS = TOOLS;

	// ------------------------------------------------------------------
	// Public
	// ------------------------------------------------------------------

	/** Show a symbol's drawings. The undo list starts over: it belongs to one chart. */
	Drawings.prototype.setDrawings = function (symbol, list) {
		this.symbol = symbol;
		this.list = (list || []).map(function (d) {
			return { id: d.id, symbol: d.symbol, kind: d.kind, points: copy(d.points), style: copy(d.style || {}) };
		});
		this.pending = null;
		this.undoStack = [];
		this.redoStack = [];
		this.select(null);
		this.chart.draw();
	};

	Drawings.prototype.setTool = function (key) {
		this.tool = TOOLS[key] ? key : null;
		this.pending = null;
		this.hover = null;
		if (this.tool) { this.select(null); }
		if (this.opts.onToolChange) { this.opts.onToolChange(this.tool); }
		this.chart.draw();
	};

	/** Esc: drop the tool, or the half-placed line, or the selection. */
	Drawings.prototype.cancel = function () {
		if (this.pending || this.tool) { this.setTool(null); return true; }
		if (this.selected) { this.select(null); this.chart.draw(); return true; }
		return false;
	};

	Drawings.prototype.deleteSelected = function () {
		if (!this.selected) { return false; }
		var drawing = this.selected;
		this.select(null);
		this.removeLocal(drawing);
		this.record({ type: 'delete', drawing: drawing });
		this.persistDelete(drawing);
		this.chart.draw();
		return true;
	};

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
	};

	/** Carry out an operation, or its opposite. */
	Drawings.prototype.apply = function (op, backwards) {
		var drawing = op.drawing;
		this.select(null);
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

	/** A drawing's two ends on screen, extended to the pane's edges as its style says: { x1, y1, x2, y2 } or null. */
	Drawings.prototype.segment = function (drawing) {
		var chart = this.chart;
		var w = chart.plotWidth();
		if (drawing.kind === 'hline') {
			var y = chart.yOfPrice(drawing.points[0].p);
			return { x1: 0, y1: y, x2: w, y2: y, ax: [], horizontal: true };
		}
		var a = drawing.points[0], b = drawing.points[1];
		var xa = chart.xOfIndex(chart.indexOfTime(a.t));
		var xb = chart.xOfIndex(chart.indexOfTime(b.t));
		var ya = chart.yOfPrice(a.p);
		var yb = chart.yOfPrice(b.p);
		var seg = { x1: xa, y1: ya, x2: xb, y2: yb, ax: [[xa, ya], [xb, yb]] };
		var style = drawing.style || {};
		// "Left" and "right" follow the anchors' order in time, whichever was placed first.
		var leftFirst = xa <= xb;
		var extendA = leftFirst ? style.extend_left : style.extend_right;
		var extendB = leftFirst ? style.extend_right : style.extend_left;
		var dx = xb - xa, dy = yb - ya;
		var far = 100000;
		if (dx === 0 && dy === 0) { return seg; }
		var len = Math.sqrt(dx * dx + dy * dy);
		if (extendA) { seg.x1 = xa - dx / len * far; seg.y1 = ya - dy / len * far; }
		if (extendB) { seg.x2 = xb + dx / len * far; seg.y2 = yb + dy / len * far; }
		return seg;
	};

	function distanceToSegment(px, py, s) {
		var dx = s.x2 - s.x1, dy = s.y2 - s.y1;
		var len2 = dx * dx + dy * dy;
		var t = len2 ? ((px - s.x1) * dx + (py - s.y1) * dy) / len2 : 0;
		t = t < 0 ? 0 : (t > 1 ? 1 : t);
		var cx = s.x1 + t * dx, cy = s.y1 + t * dy;
		return Math.sqrt((px - cx) * (px - cx) + (py - cy) * (py - cy));
	}

	/** What is under the mouse: { drawing, anchor: 0|1|null } or null. The selected drawing's anchors win. */
	Drawings.prototype.hit = function (x, y) {
		var order = this.list.slice().reverse();
		if (this.selected) {
			order.splice(order.indexOf(this.selected), 1);
			order.unshift(this.selected);
		}
		for (var i = 0; i < order.length; i++) {
			var seg = this.segment(order[i]);
			for (var k = 0; k < seg.ax.length; k++) {
				if (Math.abs(seg.ax[k][0] - x) <= HIT + 2 && Math.abs(seg.ax[k][1] - y) <= HIT + 2) {
					return { drawing: order[i], anchor: k };
				}
			}
			if (distanceToSegment(x, y, seg) <= HIT) {
				return { drawing: order[i], anchor: null };
			}
		}
		return null;
	};

	// ------------------------------------------------------------------
	// Mouse
	// ------------------------------------------------------------------

	Drawings.prototype.cursorFor = function (info) {
		if (this.tool) { return 'crosshair'; }
		var hit = this.hit(info.x, info.y);
		if (!hit) { return null; }
		return hit.anchor !== null ? 'grab' : (hit.drawing.kind === 'hline' ? 'ns-resize' : 'move');
	};

	Drawings.prototype.onDown = function (info) {
		if (this.tool) {
			var tool = TOOLS[this.tool];
			if (tool.kind === 'hline') {
				this.create({ kind: 'hline', points: [{ p: info.price }], style: copy(tool.style) });
				this.setTool(null);
			} else if (!this.pending) {
				this.pending = { t: info.time, p: info.price };
				this.hover = info;
			} else {
				this.create({
					kind: 'line',
					points: [this.pending, { t: info.time, p: info.price }],
					style: copy(tool.style)
				});
				this.setTool(null);
			}
			this.chart.draw();
			return true;
		}
		var hit = this.hit(info.x, info.y);
		if (!hit) {
			if (this.selected) { this.select(null); this.chart.draw(); }
			return false;
		}
		this.select(hit.drawing);
		this.grab = {
			drawing: hit.drawing,
			anchor: hit.anchor,
			index: info.index,
			price: info.price,
			before: { points: copy(hit.drawing.points), style: copy(hit.drawing.style) },
			startIndexes: hit.drawing.kind === 'line'
				? hit.drawing.points.map(function (p) { return this.chart.indexOfTime(p.t); }, this) : [],
			moved: false
		};
		this.hidePopover();
		this.chart.draw();
		return true;
	};

	Drawings.prototype.onMove = function (info, dragging) {
		if (this.tool) {
			this.hover = info;
			return;
		}
		if (!dragging || !this.grab) { return; }
		var g = this.grab;
		var d = g.drawing;
		var dPrice = info.price - g.price;
		var dIndex = info.index - g.index;
		if (!dPrice && !dIndex) { return; }
		g.moved = true;
		if (d.kind === 'hline') {
			d.points[0].p = g.before.points[0].p + dPrice;
		} else if (g.anchor !== null) {
			d.points[g.anchor] = { t: info.time, p: info.price };
		} else {
			for (var k = 0; k < 2; k++) {
				d.points[k] = {
					t: this.chart.timeOfIndex(g.startIndexes[k] + dIndex),
					p: g.before.points[k].p + dPrice
				};
			}
		}
	};

	Drawings.prototype.onUp = function () {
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

	Drawings.prototype.create = function (spec) {
		var drawing = {
			id: this.nextTemp--,
			symbol: this.symbol,
			kind: spec.kind,
			points: copy(spec.points),
			style: Object.assign({ color: COLORS[0], width: 1, dash: 'solid' }, spec.style)
		};
		this.list.push(drawing);
		this.record({ type: 'create', drawing: drawing });
		this.persist(drawing);
		this.select(drawing);
		this.showPopover();
	};

	// ------------------------------------------------------------------
	// Painting
	// ------------------------------------------------------------------

	Drawings.prototype.paint = function (ctx) {
		var chart = this.chart;
		var w = chart.plotWidth();
		var self = this;
		var stroke = function (drawing, seg) {
			var style = drawing.style || {};
			ctx.strokeStyle = style.color || COLORS[0];
			ctx.lineWidth = style.width || 1;
			ctx.setLineDash(DASHES[style.dash] || []);
			ctx.beginPath();
			ctx.moveTo(seg.x1, seg.horizontal ? Math.round(seg.y1) + 0.5 : seg.y1);
			ctx.lineTo(seg.x2, seg.horizontal ? Math.round(seg.y2) + 0.5 : seg.y2);
			ctx.stroke();
			ctx.setLineDash([]);
			ctx.lineWidth = 1;
		};

		this.list.forEach(function (drawing) {
			var seg = self.segment(drawing);
			stroke(drawing, seg);
			var style = drawing.style || {};
			if (drawing.kind === 'hline') {
				// The price it marks, at the right edge, and its text if any.
				ctx.fillStyle = style.color || COLORS[0];
				ctx.font = chart.colors.font;
				ctx.textAlign = 'right';
				ctx.textBaseline = 'bottom';
				ctx.fillText((style.text ? style.text + '  ' : '') + chart.formatPrice(drawing.points[0].p), w - 6, seg.y1 - 3);
			} else if (style.text) {
				ctx.fillStyle = style.color || COLORS[0];
				ctx.font = chart.colors.font;
				ctx.textAlign = 'left';
				ctx.textBaseline = 'bottom';
				ctx.fillText(style.text, seg.ax[1][0] + 6, seg.ax[1][1] - 4);
			}
			if (drawing === self.selected) {
				var handles = seg.ax.length ? seg.ax : [[w / 2, seg.y1]];
				handles.forEach(function (point) {
					ctx.fillStyle = '#ffffff';
					ctx.strokeStyle = style.color || COLORS[0];
					ctx.lineWidth = 2;
					ctx.beginPath();
					ctx.arc(point[0], point[1], 5, 0, Math.PI * 2);
					ctx.fill();
					ctx.stroke();
					ctx.lineWidth = 1;
				});
			}
		});

		// What the armed tool would draw.
		if (this.tool && this.hover) {
			var tool = TOOLS[this.tool];
			var preview = null;
			if (tool.kind === 'hline') {
				preview = { kind: 'hline', points: [{ p: this.hover.price }], style: tool.style };
			} else if (this.pending) {
				preview = { kind: 'line', points: [this.pending, { t: this.hover.time, p: this.hover.price }], style: tool.style };
			}
			if (preview) {
				ctx.globalAlpha = 0.6;
				stroke({ style: Object.assign({ color: COLORS[0], width: 1 }, preview.style) }, this.segment(preview));
				ctx.globalAlpha = 1;
			}
		}
	};

	// ------------------------------------------------------------------
	// The style popover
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
	Drawings.prototype.restyle = function (change) {
		var drawing = this.selected;
		if (!drawing) { return; }
		var before = { points: copy(drawing.points), style: copy(drawing.style) };
		Object.assign(drawing.style, change);
		if (drawing.style.text === '') { delete drawing.style.text; }
		this.record({ type: 'update', drawing: drawing, before: before, after: { points: copy(drawing.points), style: copy(drawing.style) } });
		this.persist(drawing);
		this.chart.draw();
	};

	Drawings.prototype.showPopover = function () {
		this.hidePopover();
		var drawing = this.selected;
		if (!drawing) { return; }
		var self = this;
		var box = document.createElement('div');
		box.className = 'jy-markets-popover';
		box.setAttribute('role', 'toolbar');
		box.setAttribute('aria-label', 'Line style');

		var swatches = document.createElement('span');
		swatches.className = 'jy-markets-swatches';
		COLORS.forEach(function (color) {
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'jy-markets-swatch' + (drawing.style.color === color ? ' is-on' : '');
			b.style.background = color;
			b.title = 'Colour ' + color;
			b.setAttribute('aria-label', 'Colour ' + color);
			b.addEventListener('click', function () { self.restyle({ color: color }); self.showPopover(); });
			swatches.appendChild(b);
		});
		box.appendChild(swatches);

		var select = function (label, options, current, onChange) {
			var s = document.createElement('select');
			s.title = label;
			s.setAttribute('aria-label', label);
			Object.keys(options).forEach(function (value) {
				var o = document.createElement('option');
				o.value = value;
				o.textContent = options[value];
				if (String(current) === value) { o.selected = true; }
				s.appendChild(o);
			});
			s.addEventListener('change', function () { onChange(s.value); });
			box.appendChild(s);
		};
		select('Width', { 1: '1 px', 2: '2 px', 3: '3 px', 4: '4 px' }, drawing.style.width || 1,
			function (v) { self.restyle({ width: parseInt(v, 10) }); });
		select('Style', { solid: 'Solid', dash: 'Dashed', dot: 'Dotted' }, drawing.style.dash || 'solid',
			function (v) { self.restyle({ dash: v }); });

		if (drawing.kind === 'line') {
			[['extend_left', 'Extend left'], ['extend_right', 'Extend right']].forEach(function (spec) {
				var label = document.createElement('label');
				var box2 = document.createElement('input');
				box2.type = 'checkbox';
				box2.checked = !!drawing.style[spec[0]];
				box2.addEventListener('change', function () {
					var change = {};
					change[spec[0]] = box2.checked;
					self.restyle(change);
				});
				label.appendChild(box2);
				label.appendChild(document.createTextNode(' ' + spec[1]));
				box.appendChild(label);
			});
		}

		var text = document.createElement('input');
		text.type = 'text';
		text.maxLength = 80;
		text.placeholder = 'Label';
		text.setAttribute('aria-label', 'Label');
		text.value = drawing.style.text || '';
		text.addEventListener('change', function () { self.restyle({ text: text.value.trim() }); });
		box.appendChild(text);

		var del = document.createElement('button');
		del.type = 'button';
		del.className = 'jy-markets-popover-delete';
		del.textContent = 'Delete';
		del.addEventListener('click', function () { self.deleteSelected(); });
		box.appendChild(del);

		this.chart.mainPane().el.appendChild(box);
		this.popover = box;
	};

	JM.Drawings = Drawings;
})(window);
