/**
 * Joinery Markets — the page.
 *
 * Builds the bar across the top, the chart and the watchlist, and is the only
 * file that talks to the server: it loads bars, asks for prices every few
 * seconds, and saves the member's layout, watchlist and drawings. The chart
 * itself is markets-chart.js; the lines are markets-drawings.js.
 *
 * Prices are asked for again every few seconds rather than pushed. Between
 * answers the newest bar is formed here from the latest price; each time a bar
 * closes, the newest few bars are fetched again so what stays on the chart is
 * the source's own bar, not this page's approximation of it.
 *
 * @version 1.1.0
 */
(function () {
	'use strict';

	var JM = window.JoineryMarkets;
	var M = JM.math;
	var root = document.getElementById('markets-app');
	var bootNode = document.getElementById('markets-boot');
	if (!root || !bootNode) { return; }

	var boot = JSON.parse(bootNode.textContent || '{}') || {};
	var settings = boot.settings || {};
	var api = function (action, body) { return window.joineryApi.post('joinery_markets/' + action, body); };

	var OPEN_BARS = 3000;
	var OLDER_BARS = 3000;

	var state = {
		layout: JM.indicators.normalizeLayout(boot.layout),
		watchlist: Array.isArray(boot.watchlist) ? boot.watchlist.slice() : JM.indicators.DEFAULT_WATCHLIST.slice(),
		raw: [],            // bars as the source gave them
		more: false,        // are there older bars to ask for
		loadingOlder: false,
		loadToken: 0,
		quotes: {},
		demo: !!boot.demo,
		connection: boot.connection || { status: 'none', label: '' },
		clockOffset: (boot.server_time || Date.now() / 1000) - Date.now() / 1000,
		lastDayVolume: null,
		refreshing: false
	};

	function now() { return Date.now() / 1000 + state.clockOffset; }

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) { node.className = cls; }
		if (text !== undefined) { node.textContent = text; }
		return node;
	}

	function button(cls, text, title, onClick) {
		var b = el('button', cls, text);
		b.type = 'button';
		if (title) { b.title = title; b.setAttribute('aria-label', title); }
		b.addEventListener('click', onClick);
		return b;
	}

	// ------------------------------------------------------------------
	// The page's frame
	// ------------------------------------------------------------------

	var bar = el('div', 'jy-markets-bar');
	var banner = el('div', 'jy-markets-banner');
	banner.setAttribute('role', 'status');
	var body = el('div', 'jy-markets-body');
	var chartBox = el('div');
	var side = el('aside', 'jy-markets-watch');
	side.setAttribute('aria-label', 'Watchlist');
	var notice = el('div', 'jy-markets-notice');
	notice.setAttribute('role', 'alert');
	notice.hidden = true;
	body.appendChild(chartBox);
	body.appendChild(side);
	root.appendChild(bar);
	root.appendChild(banner);
	root.appendChild(notice);
	root.appendChild(body);

	var noticeTimer = null;
	function say(text) {
		notice.textContent = text;
		notice.hidden = false;
		clearTimeout(noticeTimer);
		noticeTimer = setTimeout(function () { notice.hidden = true; }, 6000);
	}

	function failed(what) {
		return function (err) {
			say(what + ': ' + ((err && err.message) || 'the server did not answer.'));
		};
	}

	// ---- top bar ---------------------------------------------------------

	var symbolBox = el('input', 'jy-markets-symbol');
	symbolBox.type = 'text';
	symbolBox.maxLength = 32;
	symbolBox.spellcheck = false;
	symbolBox.autocomplete = 'off';
	symbolBox.setAttribute('aria-label', 'Symbol');
	symbolBox.placeholder = 'Symbol';
	symbolBox.addEventListener('keydown', function (e) {
		if (e.key === 'Enter') {
			var value = symbolBox.value.trim().toUpperCase();
			if (value) { setSymbol(value); }
			symbolBox.blur();
		} else if (e.key === 'Escape') {
			symbolBox.value = state.layout.symbol;
			symbolBox.blur();
		}
	});
	symbolBox.addEventListener('focus', function () { symbolBox.select(); });
	bar.appendChild(symbolBox);

	var intervalGroup = el('div', 'jy-markets-group');
	intervalGroup.setAttribute('role', 'group');
	intervalGroup.setAttribute('aria-label', 'Interval');
	var intervalButtons = {};
	Object.keys(M.INTERVALS).forEach(function (key) {
		intervalButtons[key] = button('jy-markets-btn', M.INTERVALS[key].label, 'Interval ' + key, function () { setInterval_(key); });
		intervalGroup.appendChild(intervalButtons[key]);
	});
	bar.appendChild(intervalGroup);

	var extButton = button('jy-markets-btn', 'Ext hours', 'Show trading before 09:30 and after 16:00', function () {
		state.layout.extended = !state.layout.extended;
		paintBar();
		saveLayout();
		loadBars();
	});
	bar.appendChild(extButton);

	var toolGroup = el('div', 'jy-markets-group');
	toolGroup.setAttribute('role', 'group');
	toolGroup.setAttribute('aria-label', 'Drawing tools');
	var toolButtons = {};
	[['hline', '―'], ['ray', '╱→'], ['trend', '╱'], ['extended', '←╱→']].forEach(function (spec) {
		var label = JM.Drawings.TOOLS[spec[0]].label;
		toolButtons[spec[0]] = button('jy-markets-btn jy-markets-tool', spec[1] + ' ' + label, label, function () {
			drawings.setTool(drawings.tool === spec[0] ? null : spec[0]);
		});
		toolGroup.appendChild(toolButtons[spec[0]]);
	});
	bar.appendChild(toolGroup);

	var menuWrap = el('div', 'jy-markets-menuwrap');
	var menuButton = button('jy-markets-btn', 'Indicators ▾', 'Add an indicator', function (e) {
		e.stopPropagation();
		menu.hidden = !menu.hidden;
		if (!menu.hidden) { paintMenu(); }
	});
	menuButton.setAttribute('aria-haspopup', 'true');
	var menu = el('div', 'jy-markets-menu');
	menu.hidden = true;
	menuWrap.appendChild(menuButton);
	menuWrap.appendChild(menu);
	bar.appendChild(menuWrap);
	document.addEventListener('click', function () { menu.hidden = true; });

	var spacer = el('span', 'jy-markets-spacer');
	bar.appendChild(spacer);

	var zoneButton = button('jy-markets-btn', '', 'Switch the time axis between exchange time and your own', function () {
		state.layout.timezone = state.layout.timezone === 'local' ? 'exchange' : 'local';
		chart.setTimezone(state.layout.timezone);
		paintBar();
		saveLayout();
	});
	bar.appendChild(zoneButton);
	bar.appendChild(button('jy-markets-btn', 'Latest ⇥', 'Jump to the newest bar and fit the price scale', function () { chart.scrollToLatest(); }));
	var watchButton = button('jy-markets-btn', 'Watchlist', 'Show or hide the watchlist', function () {
		state.layout.watchlistOpen = !state.layout.watchlistOpen;
		paintBar();
		saveLayout();
	});
	bar.appendChild(watchButton);
	var chip = el('span', 'jy-markets-chip');
	bar.appendChild(chip);

	// Connecting leaves the site: the server answers with the brokerage's own
	// sign-in address and the browser goes there.
	var connectButton = button('jy-markets-btn is-on jy-markets-connect', '', null, function () {
		connectButton.disabled = true;
		api('markets_connect', {}).then(function (data) {
			window.location.assign(data.url);
		}).catch(function (err) {
			connectButton.disabled = false;
			failed('Not connected')(err);
		});
	});
	bar.appendChild(connectButton);
	var disconnectButton = button('jy-markets-btn', 'Disconnect', 'Forget the brokerage sign-in and go back to demo data', function () {
		if (!window.confirm('Disconnect ' + state.connection.label + '? The chart goes back to demo data. Your layout, watchlist and lines stay.')) { return; }
		api('markets_disconnect', {}).then(function (data) {
			state.connection = data.connection || { status: 'none' };
			state.demo = true;
			paintBar();
			loadBars();
			poll.poke();
		}).catch(failed('The account was not disconnected'));
	});
	bar.appendChild(disconnectButton);

	function paintBar() {
		symbolBox.value = state.layout.symbol;
		Object.keys(intervalButtons).forEach(function (key) {
			intervalButtons[key].classList.toggle('is-on', key === state.layout.interval);
			intervalButtons[key].setAttribute('aria-pressed', key === state.layout.interval ? 'true' : 'false');
		});
		var intraday = M.isIntraday(state.layout.interval);
		extButton.classList.toggle('is-on', state.layout.extended && intraday);
		extButton.setAttribute('aria-pressed', state.layout.extended ? 'true' : 'false');
		extButton.disabled = !intraday;
		zoneButton.textContent = state.layout.timezone === 'local' ? 'Local time' : 'Exchange time';
		watchButton.classList.toggle('is-on', state.layout.watchlistOpen);
		side.hidden = !state.layout.watchlistOpen;
		var conn = state.connection || {};
		var lapsed = conn.status === 'reconnect';
		var days = conn.days_left;
		chip.textContent = lapsed ? conn.label + ': signed out'
			: state.demo ? 'Demo data'
			: (conn.label || 'Connected') + (typeof days === 'number' ? ' · ' + (days <= 0 ? 'sign-in ends today' : days + (days === 1 ? ' day' : ' days') + ' left') : '');
		chip.classList.toggle('is-demo', state.demo || lapsed || (typeof days === 'number' && days <= 1));
		chip.title = !state.demo && !lapsed && typeof days === 'number'
			? 'The brokerage ends a sign-in after a fixed number of days. Sign in again when it does.' : '';
		connectButton.hidden = !conn.available || conn.status === 'active';
		connectButton.textContent = lapsed ? 'Sign in to Charles Schwab again' : 'Connect Charles Schwab';
		disconnectButton.hidden = conn.status !== 'active';
		banner.hidden = !(state.demo || lapsed);
		banner.textContent = lapsed
			? 'Your Charles Schwab sign-in has ended, so prices have stopped. Sign in again to carry on.'
			: state.demo
				? 'These prices are made up. No price source is connected, so the chart is running on demo data that only looks like a market.'
					+ (conn.available ? ' Connect your Charles Schwab account for real prices.' : ' An admin of this site has to register a brokerage app before an account can be connected.')
				: '';
		chart.setWatermark(state.demo && !lapsed ? 'DEMO' : null);
	}

	// ------------------------------------------------------------------
	// Chart and drawings
	// ------------------------------------------------------------------

	var chart = new JM.Chart(chartBox, {
		now: now,
		onNeedMore: loadOlder,
		onIndicatorAction: indicatorAction,
		onHeights: function (heights) {
			state.layout.panes = heights;
			saveLayout();
		}
	});

	var drawings = new JM.Drawings(chart, {
		save: function (drawing) {
			return api('markets_drawing_save', drawing).then(function (data) { return data.drawing; });
		},
		remove: function (id) { return api('markets_drawing_delete', { id: id }); },
		onToolChange: function (tool) {
			Object.keys(toolButtons).forEach(function (key) {
				toolButtons[key].classList.toggle('is-on', key === tool);
				toolButtons[key].setAttribute('aria-pressed', key === tool ? 'true' : 'false');
			});
		},
		onError: failed('That line was not saved')
	});

	document.addEventListener('keydown', function (e) {
		var target = e.target;
		if (target && (target.tagName === 'INPUT' || target.tagName === 'SELECT' || target.tagName === 'TEXTAREA' || target.isContentEditable)) { return; }
		if (document.querySelector('dialog[open]')) { return; }
		var mod = e.ctrlKey || e.metaKey;
		if (e.key === 'Escape') {
			if (drawings.cancel()) { e.preventDefault(); }
		} else if (e.key === 'Delete' || e.key === 'Backspace') {
			if (drawings.deleteSelected()) { e.preventDefault(); }
		} else if (mod && (e.key === 'z' || e.key === 'Z') && !e.shiftKey) {
			if (drawings.undo()) { e.preventDefault(); }
		} else if (mod && (e.key === 'y' || e.key === 'Y' || ((e.key === 'z' || e.key === 'Z') && e.shiftKey))) {
			if (drawings.redo()) { e.preventDefault(); }
		}
	});

	// ------------------------------------------------------------------
	// Saving
	// ------------------------------------------------------------------

	function debounced(fn, ms) {
		var timer = null;
		return function () {
			clearTimeout(timer);
			timer = setTimeout(fn, ms);
		};
	}

	var saveLayout = debounced(function () {
		api('markets_workspace_save', { layout: state.layout }).catch(failed('Your layout was not saved'));
	}, 800);

	var saveWatchlist = debounced(function () {
		api('markets_workspace_save', { watchlist: state.watchlist }).catch(failed('Your watchlist was not saved'));
	}, 500);

	// ------------------------------------------------------------------
	// Bars
	// ------------------------------------------------------------------

	function sourceInterval() { return M.INTERVALS[state.layout.interval].source; }

	function extended() { return state.layout.extended && M.isIntraday(state.layout.interval); }

	/** The bars the chart shows: the source's, rolled up when the interval is one the page builds. */
	function display() {
		return sourceInterval() === state.layout.interval ? state.raw : M.rollUp(state.raw, state.layout.interval);
	}

	function refusal(data) {
		if (data && data.ok === false) {
			if (data.reason === 'reconnect' && state.connection.status !== 'reconnect') {
				state.connection = data.connection || { status: 'reconnect', label: state.connection.label, available: state.connection.available };
				paintBar();
			}
			return data.reason === 'reconnect'
				? 'Your price source needs connecting again.'
				: 'The price source did not answer.';
		}
		return null;
	}

	function loadBars() {
		var token = ++state.loadToken;
		var symbol = state.layout.symbol;
		state.raw = [];
		state.more = false;
		state.lastDayVolume = null;
		chart.setTitle(symbol, (state.quotes[symbol] || {}).name || '');
		chart.setData([], state.layout.interval, extended());
		chart.setMessage('Loading ' + symbol + '…');

		api('markets_bars', {
			symbol: symbol, interval: sourceInterval(), count: OPEN_BARS, extended: extended()
		}).then(function (data) {
			if (token !== state.loadToken) { return; }
			var problem = refusal(data);
			if (problem) { chart.setMessage(problem); return; }
			state.raw = data.bars || [];
			state.more = !!data.more;
			state.demo = !!data.demo;
			chart.setData(display(), state.layout.interval, extended());
			chart.setMessage(state.raw.length ? null : 'No bars for ' + symbol + '.');
			paintBar();
		}).catch(function (err) {
			if (token !== state.loadToken) { return; }
			chart.setMessage((err && err.message) || 'The bars could not be loaded.');
		});

		// Daily closes, for the day-average levels.
		api('markets_bars', { symbol: symbol, interval: 'D', count: 420 }).then(function (data) {
			if (token !== state.loadToken || refusal(data)) { return; }
			chart.setDaily(data.bars || []);
		}).catch(function () { /* the levels simply stay off */ });
	}

	function loadOlder() {
		if (!state.more || state.loadingOlder || !state.raw.length) { return; }
		state.loadingOlder = true;
		var token = state.loadToken;
		var oldest = state.raw[0][0];
		api('markets_bars', {
			symbol: state.layout.symbol, interval: sourceInterval(), to: oldest - 1, count: OLDER_BARS, extended: extended()
		}).then(function (data) {
			state.loadingOlder = false;
			if (token !== state.loadToken || refusal(data)) { return; }
			var older = (data.bars || []).filter(function (b) { return b[0] < oldest; });
			state.more = !!data.more && older.length > 0;
			if (!older.length) { return; }
			var before = display().length;
			state.raw = older.concat(state.raw);
			var shown = display();
			chart.updateBars(shown, shown.length - before);
		}).catch(function () {
			state.loadingOlder = false;
		});
	}

	/** Fetch the newest few bars again, so closed bars are the source's own. */
	function refreshNewest() {
		if (state.refreshing || state.raw.length < 3) { return; }
		state.refreshing = true;
		var token = state.loadToken;
		api('markets_bars', {
			symbol: state.layout.symbol, interval: sourceInterval(),
			from: state.raw[state.raw.length - 3][0], extended: extended()
		}).then(function (data) {
			state.refreshing = false;
			if (token !== state.loadToken || refusal(data) || !(data.bars || []).length) { return; }
			state.raw = M.mergeBars(state.raw, data.bars);
			chart.updateBars(display(), 0);
		}).catch(function () {
			state.refreshing = false;
		});
	}

	/** Fold the latest price into the newest bar, or open the next one. */
	function applyQuote(quote) {
		if (!quote || !state.raw.length) { return; }
		var useExt = extended() && quote.ext_last !== null && quote.ext_last !== undefined;
		var price = useExt ? quote.ext_last : quote.last;
		if (typeof price !== 'number' || isNaN(price)) { return; }
		var t = now();
		var key = sourceInterval();
		var last = state.raw[state.raw.length - 1];
		var slot;

		if (M.isIntraday(key)) {
			slot = M.slotContaining(t, key, extended());
		} else {
			var today = M.dayStart(t);
			if (!M.isTradingDay(today) || t - today < M.OPEN) { return; }
			var lastDay = M.dayStart(last[0]);
			var same = key === 'W' ? M.weekKey(lastDay) === M.weekKey(today) : lastDay === today;
			slot = same ? last[0] : today + M.OPEN;
		}
		if (slot === null || slot < last[0]) { return; }

		var volume = 0;
		if (typeof quote.day_volume === 'number') {
			if (state.lastDayVolume !== null && quote.day_volume > state.lastDayVolume) {
				volume = quote.day_volume - state.lastDayVolume;
			}
			state.lastDayVolume = quote.day_volume;
		}

		if (slot === last[0]) {
			if (price > last[2]) { last[2] = price; }
			if (price < last[3]) { last[3] = price; }
			last[4] = price;
			last[5] += volume;
			chart.updateBars(display(), 0);
		} else {
			state.raw.push([slot, price, price, price, price, volume]);
			chart.updateBars(display(), 0);
			refreshNewest();
		}
	}

	// ------------------------------------------------------------------
	// Symbol, interval
	// ------------------------------------------------------------------

	function setSymbol(symbol) {
		if (!/^[A-Z0-9.$\/^:_-]{1,32}$/.test(symbol)) {
			say('That is not a symbol.');
			paintBar();
			return;
		}
		if (symbol === state.layout.symbol) { paintBar(); return; }
		state.layout.symbol = symbol;
		paintBar();
		paintWatchlist();
		saveLayout();
		loadBars();
		loadDrawings();
		poll.poke();
	}

	function setInterval_(key) {
		if (key === state.layout.interval) { return; }
		state.layout.interval = key;
		paintBar();
		saveLayout();
		loadBars();
	}

	function loadDrawings() {
		var symbol = state.layout.symbol;
		drawings.setDrawings(symbol, []);
		api('markets_drawings', { symbol: symbol }).then(function (data) {
			if (symbol !== state.layout.symbol) { return; }
			drawings.setDrawings(symbol, data.drawings || []);
		}).catch(failed('Your lines could not be loaded'));
	}

	// ------------------------------------------------------------------
	// Indicators
	// ------------------------------------------------------------------

	function findIndicator(id) {
		for (var i = 0; i < state.layout.indicators.length; i++) {
			if (state.layout.indicators[i].id === id) { return state.layout.indicators[i]; }
		}
		return null;
	}

	function indicatorsChanged() {
		chart.setIndicators(state.layout.indicators);
		saveLayout();
	}

	function paintMenu() {
		menu.textContent = '';
		var defs = JM.indicators.defs;
		Object.keys(defs).forEach(function (type) {
			var def = defs[type];
			var taken = !def.multiple && state.layout.indicators.some(function (i) { return i.type === type; });
			var item = button('jy-markets-menuitem', def.name + (taken ? '  (on the chart)' : ''), null, function () {
				var top = 0;
				state.layout.indicators.forEach(function (i) {
					var n = parseInt(String(i.id).replace(/\D/g, ''), 10);
					if (n > top) { top = n; }
				});
				state.layout.indicators.push({ id: 'i' + (top + 1), type: type, params: {} });
				indicatorsChanged();
			});
			item.disabled = taken;
			menu.appendChild(item);
		});
	}

	function indicatorAction(id, action) {
		var item = findIndicator(id);
		if (!item) { return; }
		if (action === 'hide') {
			item.hidden = !item.hidden;
			indicatorsChanged();
		} else if (action === 'remove') {
			state.layout.indicators.splice(state.layout.indicators.indexOf(item), 1);
			if (state.layout.panes) { delete state.layout.panes[id]; }
			indicatorsChanged();
		} else if (action === 'settings') {
			openSettings(item);
		}
	}

	function openSettings(item) {
		var def = JM.indicators.defs[item.type];
		var values = JM.indicators.resolveParams(item.type, item.params);
		var dialog = el('dialog', 'jy-markets-dialog');
		dialog.appendChild(el('h2', null, def.name));
		var fields = {};
		def.params.forEach(function (param, n) {
			var row = el('label', 'jy-markets-field');
			var id = 'markets-set-' + n;
			var input;
			if (param.type === 'select') {
				input = el('select');
				Object.keys(param.options).forEach(function (value) {
					var option = el('option', null, param.options[value]);
					option.value = value;
					if (values[param.key] === value) { option.selected = true; }
					input.appendChild(option);
				});
			} else {
				input = el('input');
				if (param.type === 'bool') {
					input.type = 'checkbox';
					input.checked = !!values[param.key];
				} else if (param.type === 'color') {
					input.type = 'color';
					input.value = values[param.key];
				} else {
					input.type = 'number';
					input.step = param.type === 'int' ? '1' : 'any';
					if (param.min !== undefined) { input.min = param.min; }
					if (param.max !== undefined) { input.max = param.max; }
					input.value = values[param.key];
				}
			}
			input.id = id;
			fields[param.key] = input;
			var text = el('span', null, param.label);
			if (param.type === 'bool') { row.classList.add('is-check'); row.appendChild(input); row.appendChild(text); }
			else { row.appendChild(text); row.appendChild(input); }
			dialog.appendChild(row);
		});
		var actions = el('div', 'jy-markets-dialog-actions');
		actions.appendChild(button('jy-markets-btn', 'Defaults', null, function () {
			item.params = {};
			indicatorsChanged();
			dialog.close();
		}));
		actions.appendChild(button('jy-markets-btn', 'Cancel', null, function () { dialog.close(); }));
		actions.appendChild(button('jy-markets-btn is-on', 'Save', null, function () {
			var params = {};
			def.params.forEach(function (param) {
				var input = fields[param.key];
				params[param.key] = param.type === 'bool' ? input.checked : input.value;
			});
			item.params = JM.indicators.resolveParams(item.type, params);
			indicatorsChanged();
			dialog.close();
		}));
		dialog.appendChild(actions);
		dialog.addEventListener('close', function () { dialog.remove(); });
		root.appendChild(dialog);
		dialog.showModal();
	}

	// ------------------------------------------------------------------
	// Watchlist
	// ------------------------------------------------------------------

	var watchRows = {};
	var dragSymbol = null;

	function signed(value, digits) {
		if (typeof value !== 'number' || isNaN(value)) { return '–'; }
		return (value >= 0 ? '+' : '') + value.toFixed(digits);
	}

	function paintWatchlist() {
		side.textContent = '';
		watchRows = {};
		var head = el('div', 'jy-markets-watch-head');
		head.appendChild(el('strong', null, 'Watchlist'));
		var add = el('input');
		add.type = 'text';
		add.maxLength = 32;
		add.placeholder = 'Add symbol';
		add.setAttribute('aria-label', 'Add a symbol to the watchlist');
		add.spellcheck = false;
		add.addEventListener('keydown', function (e) {
			if (e.key !== 'Enter') { return; }
			var symbol = add.value.trim().toUpperCase();
			if (!/^[A-Z0-9.$\/^:_-]{1,32}$/.test(symbol)) { say('That is not a symbol.'); return; }
			if (state.watchlist.indexOf(symbol) >= 0) { add.value = ''; return; }
			if (state.watchlist.length >= (settings.max_watchlist || 50)) { say('The watchlist is full.'); return; }
			state.watchlist.push(symbol);
			saveWatchlist();
			paintWatchlist();
			poll.poke();
		});
		head.appendChild(add);
		side.appendChild(head);

		var table = el('table', 'jy-markets-watch-table');
		var thead = el('thead');
		var hr = el('tr');
		['Symbol', 'Last', 'Chg', 'Chg%', 'Ext', ''].forEach(function (text) { hr.appendChild(el('th', null, text)); });
		thead.appendChild(hr);
		table.appendChild(thead);
		var tbody = el('tbody');
		state.watchlist.forEach(function (symbol) {
			var tr = el('tr', symbol === state.layout.symbol ? 'is-on' : null);
			tr.draggable = true;
			tr.tabIndex = 0;
			var cells = { symbol: el('td', 'jy-markets-watch-sym', symbol), last: el('td'), chg: el('td'), pct: el('td'), ext: el('td') };
			Object.keys(cells).forEach(function (k) { tr.appendChild(cells[k]); });
			var x = el('td');
			x.appendChild(button('jy-markets-legend-btn', '✕', 'Remove ' + symbol + ' from the watchlist', function (e) {
				e.stopPropagation();
				state.watchlist.splice(state.watchlist.indexOf(symbol), 1);
				saveWatchlist();
				paintWatchlist();
			}));
			tr.appendChild(x);
			tr.addEventListener('click', function () { setSymbol(symbol); });
			tr.addEventListener('keydown', function (e) { if (e.key === 'Enter') { setSymbol(symbol); } });
			tr.addEventListener('dragstart', function (e) {
				dragSymbol = symbol;
				e.dataTransfer.effectAllowed = 'move';
				e.dataTransfer.setData('text/plain', symbol);
			});
			tr.addEventListener('dragover', function (e) { if (dragSymbol && dragSymbol !== symbol) { e.preventDefault(); } });
			tr.addEventListener('drop', function (e) {
				e.preventDefault();
				if (!dragSymbol || dragSymbol === symbol) { return; }
				var from = state.watchlist.indexOf(dragSymbol);
				state.watchlist.splice(from, 1);
				state.watchlist.splice(state.watchlist.indexOf(symbol) + (from <= state.watchlist.indexOf(symbol) ? 1 : 0), 0, dragSymbol);
				dragSymbol = null;
				saveWatchlist();
				paintWatchlist();
			});
			tr.addEventListener('dragend', function () { dragSymbol = null; });
			tbody.appendChild(tr);
			watchRows[symbol] = cells;
		});
		table.appendChild(tbody);
		side.appendChild(table);
		paintQuotes();
	}

	function paintQuotes() {
		Object.keys(watchRows).forEach(function (symbol) {
			var q = state.quotes[symbol];
			var cells = watchRows[symbol];
			if (!q) { return; }
			var cls = q.change >= 0 ? 'is-up' : 'is-down';
			cells.last.textContent = chart.formatPrice(q.last);
			cells.chg.textContent = signed(q.change, 2);
			cells.pct.textContent = signed(q.change_pct, 2) + '%';
			cells.chg.className = cells.pct.className = cls;
			var hasExt = typeof q.ext_change_pct === 'number';
			cells.ext.textContent = hasExt ? signed(q.ext_change_pct, 2) + '%' : '';
			cells.ext.className = hasExt ? (q.ext_change_pct >= 0 ? 'is-up' : 'is-down') : '';
			if (q.name) { cells.symbol.title = q.name; }
		});
	}

	// ------------------------------------------------------------------
	// The live loop
	// ------------------------------------------------------------------

	var poll = window.joineryPoll.create({
		action: 'joinery_markets/markets_quotes',
		body: function () {
			// A sign-in that has ended stays ended until the member signs in
			// again, which reloads the page: nothing to ask meanwhile.
			if (state.connection.status === 'reconnect') { return null; }
			var symbols = state.watchlist.slice();
			if (symbols.indexOf(state.layout.symbol) < 0) { symbols.push(state.layout.symbol); }
			return { symbols: symbols };
		},
		interval: function () { return (settings.poll_seconds || 3) * 1000; },
		onData: function (data) {
			if (!data || data.ok === false) { refusal(data); return; }
			state.quotes = data.quotes || {};
			if (data.server_time) { state.clockOffset = data.server_time - Date.now() / 1000; }
			var days = state.connection.days_left;
			if (data.connection) { state.connection = data.connection; }
			if (state.demo !== !!data.demo || days !== state.connection.days_left) { state.demo = !!data.demo; paintBar(); }
			var quote = state.quotes[state.layout.symbol];
			if (quote && quote.name) { chart.setTitle(state.layout.symbol, quote.name); }
			paintQuotes();
			applyQuote(quote);
		}
	});

	// The countdown on the price tag ticks between answers.
	setInterval(function () { if (!document.hidden) { chart.draw(); } }, 1000);

	// ------------------------------------------------------------------
	// Start
	// ------------------------------------------------------------------

	chart.setTimezone(state.layout.timezone);
	chart.setHeights(state.layout.panes);
	chart.setIndicators(state.layout.indicators);
	paintBar();
	paintWatchlist();
	loadBars();
	if (boot.drawings_symbol === state.layout.symbol) {
		drawings.setDrawings(state.layout.symbol, boot.drawings || []);
	} else {
		loadDrawings();
	}
	poll.start();
	poll.poke();

	// What the brokerage sign-in came back with, said once and then taken out
	// of the address so a reload does not say it again.
	var arrived = new URLSearchParams(window.location.search);
	var outcome = arrived.get('connected') ? 'connected' : arrived.get('connect');
	if (outcome) {
		var words = {
			connected: null,
			cancelled: 'The sign-in was not completed, so nothing was connected.'
		};
		if (words[outcome]) { say(words[outcome]); }
		window.history.replaceState(null, '', window.location.pathname);
	}

	JM.app = { state: state, chart: chart, drawings: drawings };
})();
