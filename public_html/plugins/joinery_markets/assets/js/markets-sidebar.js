/**
 * Joinery Markets — the drawing toolbar down the left of the chart.
 *
 * From the top: the cursor (cross, dot, arrow, eraser), the line tools
 * (lines, channels, pitchforks), the Fibonacci and Gann tools, the patterns,
 * the forecasting and measuring tools, the brushes, arrows and shapes; then
 * the measure tool; then the
 * magnet, stay in drawing mode, lock all drawings, hide all drawings; then
 * remove all drawings.
 *
 * A group's button shows the tool last picked from it, and a click arms that
 * tool. The narrow arrow on the button's right opens the group's menu: every
 * tool by section, its keyboard shortcut, and a star that puts it on the
 * favourites bar floating over the chart.
 *
 * What the member chose (each group's last tool, favourites, the magnet and
 * the switches) is kept in layout.tools, which markets-app.js saves with the
 * rest of the layout.
 *
 * Shortcuts (Alt, or Option on a Mac): T trendline, F Fib retracement arm the
 * tool; H horizontal line, J horizontal ray, V vertical line, C crossline
 * drop one where the mouse is; Alt+Shift+R arms the rectangle.
 *
 * @version 1.4.0
 */
(function (root) {
	'use strict';

	var JM = root.JoineryMarkets = root.JoineryMarkets || {};
	var T = JM.tools;

	var SHORTCUTS = { KeyT: 'trend', KeyH: 'hline', KeyJ: 'hray', KeyV: 'vline', KeyC: 'cross', KeyF: 'fib' };
	var SHIFT_SHORTCUTS = { KeyR: 'rectangle' };

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) { node.className = cls; }
		if (text !== undefined) { node.textContent = text; }
		return node;
	}

	function iconButton(cls, icon, label, onClick) {
		var b = el('button', cls);
		b.type = 'button';
		b.innerHTML = icon;
		b.title = label;
		b.setAttribute('aria-label', label);
		b.addEventListener('click', onClick);
		return b;
	}

	/** layout.tools, with anything missing or unknown put right. */
	function normalize(saved) {
		saved = saved && typeof saved === 'object' && !Array.isArray(saved) ? saved : {};
		var out = { cursor: 'cross', favorites: [], magnet: null, magnetMode: 'weak', stay: false, locked: false, hidden: false };
		T.GROUPS.forEach(function (group) {
			var key = saved[group.key];
			out[group.key] = T.TOOLS[key] && T.TOOLS[key].group === group.key ? key : group.first;
		});
		if (T.CURSORS.some(function (c) { return c.key === saved.cursor; }) && saved.cursor !== 'eraser') { out.cursor = saved.cursor; }
		if (Array.isArray(saved.favorites)) {
			out.favorites = saved.favorites.filter(function (k, n, all) { return T.TOOLS[k] && all.indexOf(k) === n; });
		}
		out.magnetMode = saved.magnetMode === 'strong' ? 'strong' : 'weak';
		out.magnet = saved.magnet === 'weak' || saved.magnet === 'strong' ? saved.magnet : null;
		out.stay = !!saved.stay;
		out.locked = !!saved.locked;
		out.hidden = !!saved.hidden;
		return out;
	}

	/**
	 * @param nav      the <nav> to fill
	 * @param favBar   the favourites bar's element, over the chart
	 * @param opts     { drawings, chart, tools (layout.tools, changed in place), onSave(), say(text) }
	 */
	function Sidebar(nav, favBar, opts) {
		this.nav = nav;
		this.favBar = favBar;
		this.opts = opts;
		this.drawings = opts.drawings;
		this.chart = opts.chart;
		this.state = opts.tools;
		this.eraser = false;
		this.flyout = null;
		this.buttons = {};
		this.build();
		this.apply();

		var self = this;
		document.addEventListener('click', function (e) {
			if (self.flyout && !self.flyout.contains(e.target)) { self.closeFlyout(); }
		});
		document.addEventListener('keydown', function (e) { self.onKey(e); });
	}

	Sidebar.normalize = normalize;

	Sidebar.prototype.save = function () { if (this.opts.onSave) { this.opts.onSave(); } };

	Sidebar.prototype.build = function () {
		var self = this;
		var nav = this.nav;
		nav.textContent = '';
		nav.setAttribute('aria-label', 'Drawing tools');

		// The cursor group.
		this.buttons.cursor = this.groupButton('cursor', 'Cursors', function () {
			self.pickCursor(self.state.cursor);
		}, function (anchor) { self.openCursorMenu(anchor); });

		T.GROUPS.forEach(function (group) {
			self.buttons[group.key] = self.groupButton(group.key, group.label, function () {
				var key = self.state[group.key];
				self.drawings.setTool(self.drawings.tool === key ? null : key);
			}, function (anchor) { self.openToolMenu(group, anchor); });
		});

		nav.appendChild(el('hr', 'jy-markets-tools-rule'));

		this.buttons.measure = iconButton('jy-markets-toolbtn', T.ICON.measure, 'Measure (Shift and click)', function (e) {
			e.stopPropagation();
			self.drawings.setMeasure(!self.drawings.measuring);
		});
		nav.appendChild(this.buttons.measure);

		nav.appendChild(el('hr', 'jy-markets-tools-rule'));

		this.buttons.magnet = this.groupButton('magnet', 'Magnet', function () {
			self.state.magnet = self.state.magnet ? null : self.state.magnetMode;
			self.apply();
			self.save();
		}, function (anchor) { self.openMagnetMenu(anchor); });

		this.buttons.stay = this.toggle('stay', T.ICON.stay, 'Stay in drawing mode');
		this.buttons.locked = this.toggle('locked', T.ICON.lock, 'Lock all drawings');
		this.buttons.hidden = this.toggle('hidden', T.ICON.eye, 'Hide all drawings');

		nav.appendChild(el('hr', 'jy-markets-tools-rule'));

		nav.appendChild(iconButton('jy-markets-toolbtn', T.ICON.trash, 'Remove all drawings', function () {
			var n = self.drawings.count();
			if (!n) { return; }
			if (!window.confirm('Remove all ' + n + (n === 1 ? ' drawing' : ' drawings') + ' from this chart? Ctrl+Z puts them back.')) { return; }
			self.drawings.removeAll();
		}));
	};

	/** A button with a main part and a narrow arrow that opens a menu. */
	Sidebar.prototype.groupButton = function (key, label, onMain, onMenu) {
		var wrap = el('div', 'jy-markets-toolgroup');
		var main = iconButton('jy-markets-toolbtn', '', label, function (e) {
			e.stopPropagation();
			onMain();
		});
		var more = el('button', 'jy-markets-toolmore', '›');
		more.type = 'button';
		more.title = label + ': more';
		more.setAttribute('aria-label', label + ': show all');
		more.setAttribute('aria-haspopup', 'true');
		more.addEventListener('click', function (e) {
			e.stopPropagation();
			if (this.flyout && this.flyout.dataset.group === key) { this.closeFlyout(); return; }
			onMenu(wrap);
		}.bind(this));
		wrap.appendChild(main);
		wrap.appendChild(more);
		this.nav.appendChild(wrap);
		return main;
	};

	Sidebar.prototype.toggle = function (key, icon, label) {
		var self = this;
		var b = iconButton('jy-markets-toolbtn', icon, label, function () {
			self.state[key] = !self.state[key];
			self.apply();
			self.save();
		});
		this.nav.appendChild(b);
		return b;
	};

	// ------------------------------------------------------------------
	// Menus
	// ------------------------------------------------------------------

	Sidebar.prototype.closeFlyout = function () {
		if (this.flyout && this.flyout.parentNode) { this.flyout.parentNode.removeChild(this.flyout); }
		this.flyout = null;
	};

	Sidebar.prototype.openFlyout = function (key, anchor, fill) {
		this.closeFlyout();
		var box = el('div', 'jy-markets-flyout');
		box.dataset.group = key;
		box.setAttribute('role', 'menu');
		fill(box);
		box.addEventListener('click', function (e) { e.stopPropagation(); });
		var host = this.nav.parentNode;
		host.appendChild(box);
		var hostRect = host.getBoundingClientRect();
		var a = anchor.getBoundingClientRect();
		box.style.left = (a.right - hostRect.left + 6) + 'px';
		var top = a.top - hostRect.top;
		var room = host.clientHeight - box.offsetHeight - 4;
		box.style.top = Math.max(0, Math.min(top, room)) + 'px';
		this.flyout = box;
	};

	Sidebar.prototype.menuItem = function (box, icon, label, shortcut, isOn, onPick, star) {
		var row = el('div', 'jy-markets-flyitem' + (isOn ? ' is-on' : ''));
		var pick = el('button', 'jy-markets-flypick');
		pick.type = 'button';
		pick.setAttribute('role', 'menuitem');
		pick.innerHTML = icon;
		pick.appendChild(el('span', 'jy-markets-flylabel', label));
		if (shortcut) { pick.appendChild(el('span', 'jy-markets-flykey', shortcut.replace(/\+/g, ' + '))); }
		pick.addEventListener('click', onPick);
		row.appendChild(pick);
		if (star) { row.appendChild(star); }
		box.appendChild(row);
	};

	Sidebar.prototype.openToolMenu = function (group, anchor) {
		var self = this;
		this.openFlyout(group.key, anchor, function (box) {
			var section = null;
			T.ORDER.forEach(function (key) {
				var tool = T.TOOLS[key];
				if (tool.group !== group.key) { return; }
				if (tool.section !== section) {
					if (section !== null) { box.appendChild(el('hr', 'jy-markets-flyrule')); }
					section = tool.section;
					box.appendChild(el('div', 'jy-markets-flyhead', section));
				}
				var fav = self.state.favorites.indexOf(key) >= 0;
				var star = el('button', 'jy-markets-flystar' + (fav ? ' is-on' : ''));
				star.type = 'button';
				star.innerHTML = T.ICON.star;
				star.title = fav ? 'Remove from favourites' : 'Add to favourites';
				star.setAttribute('aria-label', star.title + ': ' + tool.label);
				star.setAttribute('aria-pressed', fav ? 'true' : 'false');
				star.addEventListener('click', function () {
					self.toggleFavorite(key);
					var on = self.state.favorites.indexOf(key) >= 0;
					star.classList.toggle('is-on', on);
					star.setAttribute('aria-pressed', on ? 'true' : 'false');
					star.title = on ? 'Remove from favourites' : 'Add to favourites';
				});
				self.menuItem(box, tool.icon, tool.label, tool.shortcut, self.drawings.tool === key, function () {
					self.state[group.key] = key;
					self.closeFlyout();
					self.drawings.setTool(key);
					self.save();
				}, star);
			});
		});
	};

	Sidebar.prototype.openCursorMenu = function (anchor) {
		var self = this;
		this.openFlyout('cursor', anchor, function (box) {
			T.CURSORS.forEach(function (c) {
				var on = c.key === 'eraser' ? self.eraser : (!self.eraser && c.key === self.state.cursor);
				self.menuItem(box, T.ICON[c.key], c.label, null, on, function () {
					self.closeFlyout();
					self.pickCursor(c.key);
				});
			});
		});
	};

	Sidebar.prototype.openMagnetMenu = function (anchor) {
		var self = this;
		this.openFlyout('magnet', anchor, function (box) {
			[['weak', 'Weak magnet', T.ICON.magnet], ['strong', 'Strong magnet', T.ICON.magnet_strong]].forEach(function (m) {
				self.menuItem(box, m[2], m[1], null, self.state.magnet === m[0], function () {
					self.closeFlyout();
					self.state.magnetMode = m[0];
					self.state.magnet = m[0];
					self.apply();
					self.save();
				});
			});
		});
	};

	// ------------------------------------------------------------------
	// Choices
	// ------------------------------------------------------------------

	Sidebar.prototype.pickCursor = function (key) {
		this.drawings.setTool(null);
		if (this.drawings.measuring) { this.drawings.setMeasure(false); }
		this.eraser = key === 'eraser';
		if (!this.eraser) { this.state.cursor = key; this.save(); }
		this.apply();
	};

	Sidebar.prototype.toggleFavorite = function (key) {
		var at = this.state.favorites.indexOf(key);
		if (at >= 0) { this.state.favorites.splice(at, 1); } else { this.state.favorites.push(key); }
		this.paintFavorites();
		this.save();
	};

	/** Push the state out to the chart and drawings, and paint the buttons. */
	Sidebar.prototype.apply = function () {
		var s = this.state;
		var d = this.drawings;
		d.setMagnet(s.magnet);
		d.setStay(s.stay);
		d.setLocked(s.locked);
		d.setHidden(s.hidden);
		d.setEraser(this.eraser);
		this.chart.setCursorMode(this.eraser ? 'eraser' : s.cursor);
		this.paint();
	};

	/** Light the button of whatever is in use. Called again whenever the armed tool changes. */
	Sidebar.prototype.paint = function () {
		var s = this.state;
		var armed = this.drawings.tool;
		var on = function (button, yes) {
			button.classList.toggle('is-on', !!yes);
			button.setAttribute('aria-pressed', yes ? 'true' : 'false');
		};
		this.buttons.cursor.innerHTML = T.ICON[this.eraser ? 'eraser' : s.cursor];
		on(this.buttons.cursor, !armed && !this.drawings.measuring);
		on(this.buttons.measure, !!this.drawings.measuring);
		var self = this;
		T.GROUPS.forEach(function (group) {
			var shownKey = armed && T.TOOLS[armed].group === group.key ? armed : s[group.key];
			self.buttons[group.key].innerHTML = T.TOOLS[shownKey].icon;
			self.buttons[group.key].title = T.TOOLS[shownKey].label;
			self.buttons[group.key].setAttribute('aria-label', T.TOOLS[shownKey].label);
			on(self.buttons[group.key], armed && T.TOOLS[armed].group === group.key);
		});
		this.buttons.magnet.innerHTML = T.ICON[s.magnetMode === 'strong' ? 'magnet_strong' : 'magnet'];
		this.buttons.magnet.title = s.magnet ? (s.magnet === 'strong' ? 'Strong magnet: on' : 'Weak magnet: on') : 'Magnet: off';
		on(this.buttons.magnet, !!s.magnet);
		on(this.buttons.stay, s.stay);
		this.buttons.locked.innerHTML = T.ICON[s.locked ? 'lock' : 'unlock'];
		this.buttons.locked.title = s.locked ? 'Unlock all drawings' : 'Lock all drawings';
		on(this.buttons.locked, s.locked);
		this.buttons.hidden.innerHTML = T.ICON[s.hidden ? 'eye_off' : 'eye'];
		this.buttons.hidden.title = s.hidden ? 'Show all drawings' : 'Hide all drawings';
		on(this.buttons.hidden, s.hidden);
		this.paintFavorites();
	};

	Sidebar.prototype.paintFavorites = function () {
		var self = this;
		var bar = this.favBar;
		bar.textContent = '';
		bar.hidden = !this.state.favorites.length;
		this.state.favorites.forEach(function (key) {
			var tool = T.TOOLS[key];
			var b = iconButton('jy-markets-toolbtn' + (self.drawings.tool === key ? ' is-on' : ''), tool.icon, tool.label, function () {
				self.drawings.setTool(self.drawings.tool === key ? null : key);
			});
			bar.appendChild(b);
		});
	};

	Sidebar.prototype.onKey = function (e) {
		if (e.key === 'Escape' && this.flyout) { this.closeFlyout(); return; }
		if (!e.altKey || e.ctrlKey || e.metaKey) { return; }
		var target = e.target;
		if (target && (target.tagName === 'INPUT' || target.tagName === 'SELECT' || target.tagName === 'TEXTAREA' || target.isContentEditable)) { return; }
		if (document.querySelector('dialog[open]')) { return; }
		var key = (e.shiftKey ? SHIFT_SHORTCUTS : SHORTCUTS)[e.code];
		if (!key) { return; }
		e.preventDefault();
		var tool = T.TOOLS[key];
		this.state[tool.group] = key;
		if (tool.clicks === 1) {
			if (!this.drawings.placeAtMouse(key)) { this.drawings.setTool(key); }
		} else {
			this.drawings.setTool(key);
		}
		this.paint();
	};

	JM.Sidebar = Sidebar;
})(window);
