/**
 * sign-editor.js - the Signatures editor: name the signers, place the boxes
 * on the document's pages, set the options, send.
 *
 * The page hands over the draft as JSON (#sign-boot). The PDF's pages are
 * drawn by JoineryPdfPages; a box is a plain element laid over its page and
 * positioned by percentages of it, so it stays put at any width. A box's
 * place is kept in points from the page's top-left corner, the same numbers
 * the finished PDF is stamped with.
 *
 * Every change is saved a moment later (sign/request_save, which takes the
 * whole layout). A person or box made here carries a key of the browser's own
 * until the save answers with its row id.
 *
 * "I am the only signer" (S.only_signer) leaves the document, its title and
 * its boxes: everything about other people and sending is hidden, every box is
 * the signed-in admin's (boot.me), and the button goes to the page where they
 * sign it (admin_sign_alone). An admin with a passkey can have it sign too.
 *
 * @version 1.3.0 - Confirm with my passkey; the date and time box
 * @version 1.2.0 - I am the only signer
 */
(function () {
	'use strict';

	var root = document.getElementById('sign-editor');
	var bootEl = document.getElementById('sign-boot');
	if (!root || !bootEl || !window.joineryApi) {
		return;
	}
	var api = window.joineryApi;
	var boot = JSON.parse(bootEl.textContent);
	var S = boot.state;            // the draft: title, options, signers, fields, pages
	var limits = boot.limits;

	var COLOURS = ['#1a56db', '#c2410c', '#15803d', '#7e22ce', '#be123c', '#0e7490', '#a16207', '#4d7c0f'];
	var KINDS = [
		{ kind: 'signature', label: 'Signature', w: 150, h: 50 },
		{ kind: 'initials', label: 'Initials', w: 60, h: 40 },
		{ kind: 'date', label: 'Date signed', w: 90, h: 16 },
		{ kind: 'datetime', label: 'Date and time signed', w: 170, h: 16 },
		{ kind: 'name', label: 'Name', w: 150, h: 16 },
		{ kind: 'text', label: 'Text', w: 150, h: 16 },
		{ kind: 'checkbox', label: 'Checkbox', w: 14, h: 14 }
	];
	var RATIO = { signature: 3, initials: 1.5, checkbox: 1 };

	var activeSigner = null;       // key of the signer new boxes are for
	var armed = null;              // kind waiting to be dropped on a page
	var selected = null;           // key of the selected box
	var pageEls = {};              // page number -> its box element
	var boxEls = {};               // box key -> element
	var serial = 0;
	var dirty = false;
	var saving = false;
	var saveTimer = null;
	var failed = false;

	// ---- small helpers -----------------------------------------------------

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (name) {
			var value = attrs[name];
			if (name === 'text') {
				node.textContent = value;
			} else if (name === 'on') {
				Object.keys(value).forEach(function (event) { node.addEventListener(event, value[event]); });
			} else if (name === 'class') {
				node.className = value;
			} else if (value === true) {
				node.setAttribute(name, '');
			} else if (value !== false && value !== null && value !== undefined) {
				node.setAttribute(name, value);
			}
		});
		(children || []).forEach(function (child) {
			if (child) {
				node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
			}
		});
		return node;
	}

	function clear(node) {
		while (node.firstChild) {
			node.removeChild(node.firstChild);
		}
	}

	function newKey(prefix) {
		serial += 1;
		return prefix + serial + '-' + Date.now().toString(36);
	}

	function signerByKey(key) {
		for (var i = 0; i < S.signers.length; i++) {
			if (S.signers[i].key === key) {
				return S.signers[i];
			}
		}
		return null;
	}

	function fieldByKey(key) {
		for (var i = 0; i < S.fields.length; i++) {
			if (S.fields[i].key === key) {
				return S.fields[i];
			}
		}
		return null;
	}

	function colourOf(signerKey) {
		var index = 0;
		S.signers.filter(function (s) { return s.role === 'signer'; }).forEach(function (s, i) {
			if (s.key === signerKey) {
				index = i;
			}
		});
		return COLOURS[index % COLOURS.length];
	}

	function kindInfo(kind) {
		for (var i = 0; i < KINDS.length; i++) {
			if (KINDS[i].kind === kind) {
				return KINDS[i];
			}
		}
		return kindInfo('text');
	}

	// ---- saving ------------------------------------------------------------

	var statusEl = el('span', { class: 'jy-sign-save', role: 'status' });

	function say(text, isError) {
		statusEl.textContent = text;
		statusEl.classList.toggle('is-error', !!isError);
	}

	function changed() {
		dirty = true;
		clear(sendPanel);      // what it said was about the draft before this change
		say('Saving…');
		clearTimeout(saveTimer);
		saveTimer = setTimeout(save, 700);
	}

	function payload() {
		return {
			request_id: S.id,
			title: S.title,
			message: S.message,
			in_order: S.in_order ? 1 : 0,
			only_signer: S.only_signer ? 1 : 0,
			expire_days: S.expire_days,
			remind_days: S.remind_days,
			signers: S.signers.map(function (s) {
				return { key: s.key, role: s.role, name: s.name, email: s.email, order: s.order, passkey: s.passkey ? 1 : 0 };
			}),
			fields: S.fields.map(function (f) {
				return {
					key: f.key, signer: f.signer, kind: f.kind, page: f.page, x: f.x, y: f.y, w: f.w, h: f.h,
					required: f.required ? 1 : 0, label: f.label, size: f.size
				};
			})
		};
	}

	/** Save now. Resolves true when everything on screen is saved. */
	function save() {
		clearTimeout(saveTimer);
		if (saving) {
			return saving;
		}
		if (!dirty) {
			return Promise.resolve(!failed);
		}
		dirty = false;
		saving = api.post('sign/request_save', payload()).then(function (answer) {
			// Only the keys are taken from the answer: the person may have
			// changed more while it was on its way.
			rekey(answer.keys || {}, answer.field_keys || {});
			saving = false;
			failed = false;
			if (dirty) {
				return save();
			}
			say('All changes saved');
			return true;
		}).catch(function (error) {
			saving = false;
			failed = true;
			dirty = true;
			say((error && error.message) || 'Not saved. Check your connection.', true);
			return false;
		});
		return saving;
	}

	function rekey(signerKeys, fieldKeys) {
		S.signers.forEach(function (s) {
			var id = signerKeys[s.key];
			if (id && id !== s.key) {
				S.fields.forEach(function (f) {
					if (f.signer === s.key) {
						f.signer = id;
					}
				});
				if (activeSigner === s.key) {
					activeSigner = id;
				}
				s.key = id;
			}
		});
		S.fields.forEach(function (f) {
			var id = fieldKeys[f.key];
			if (id && id !== f.key) {
				if (boxEls[f.key]) {
					boxEls[id] = boxEls[f.key];
					boxEls[id].setAttribute('data-key', id);
					delete boxEls[f.key];
				}
				if (selected === f.key) {
					selected = id;
				}
				f.key = id;
			}
		});
		// Nothing is drawn again: the person may be typing in one of the rows.
	}

	window.addEventListener('beforeunload', function (event) {
		if (dirty || saving) {
			event.preventDefault();
			event.returnValue = '';
		}
	});

	// ---- the side panel ----------------------------------------------------

	var peopleEl = el('div', { class: 'jy-sign-people' });
	var toolsEl = el('div', { class: 'jy-sign-tools' });
	var boxPanel = el('div', { class: 'jy-sign-boxpanel' });
	var sendPanel = el('div', { class: 'jy-sign-sendpanel' });
	var pagesEl = el('div', { class: 'jy-sign-pages' });
	var hintEl = el('p', { class: 'jy-sign-hint' });

	function input(value, attrs, onChange) {
		var node = el('input', Object.assign({ class: 'form-control', type: 'text' }, attrs || {}));
		node.value = value === null || value === undefined ? '' : value;
		node.addEventListener('input', function () { onChange(node.value); });
		return node;
	}

	function labelled(text, control) {
		return el('label', { class: 'jy-sign-field' }, [el('span', { class: 'form-label', text: text }), control]);
	}

	function check(text, value, onChange) {
		var box = el('input', { type: 'checkbox', class: 'form-check-input' });
		box.checked = !!value;
		box.addEventListener('change', function () { onChange(box.checked); });
		return el('label', { class: 'form-check' }, [box, el('span', { class: 'form-check-label', text: text })]);
	}

	function renderPeople() {
		clear(peopleEl);
		if (!signerByKey(activeSigner) || signerByKey(activeSigner).role !== 'signer') {
			var first = S.signers.filter(function (s) { return s.role === 'signer'; })[0];
			activeSigner = first ? first.key : null;
		}
		S.signers.forEach(function (s) {
			var isSigner = s.role === 'signer';
			var row = el('div', { class: 'jy-sign-person' + (s.key === activeSigner ? ' is-active' : '') });
			var swatch = el('button', {
				type: 'button', class: 'jy-sign-swatch', title: isSigner ? 'Place boxes for this signer' : 'Receives a copy',
				'aria-pressed': s.key === activeSigner ? 'true' : 'false',
				on: { click: function () { if (isSigner) { activeSigner = s.key; renderPeople(); renderTools(); } } }
			});
			swatch.style.background = isSigner ? colourOf(s.key) : 'transparent';
			swatch.disabled = !isSigner;
			var name = input(s.name, { placeholder: 'Name', 'aria-label': 'Name', maxlength: 120 }, function (v) { s.name = v; changed(); });
			var email = input(s.email, { placeholder: 'Email', 'aria-label': 'Email', type: 'email', maxlength: 254 }, function (v) { s.email = v; changed(); });
			var remove = el('button', {
				type: 'button', class: 'btn btn-ghost btn-sm', title: 'Remove', 'aria-label': 'Remove ' + (s.name || 'this person'), text: '×',
				on: { click: function () { removeSigner(s.key); } }
			});
			var top = el('div', { class: 'jy-sign-person-top' }, [swatch,
				el('span', { class: 'jy-sign-role', text: isSigner ? 'Signer' : 'Gets a copy' }), remove]);
			row.appendChild(top);
			row.appendChild(name);
			row.appendChild(email);
			if (isSigner) {
				// Their passkey on this site signs what they sign; sending checks they have one.
				row.appendChild(check('Confirm with a passkey', s.passkey, function (v) { s.passkey = v; changed(); }));
			}
			if (S.in_order && isSigner) {
				var order = input(s.order, { type: 'number', min: 1, max: limits.people, 'aria-label': 'Order' }, function (v) {
					s.order = Math.max(1, Math.min(limits.people, parseInt(v, 10) || 1));
					changed();
				});
				row.appendChild(labelled('Signs in group', order));
			}
			peopleEl.appendChild(row);
		});
		var full = S.signers.length >= limits.people;
		peopleEl.appendChild(el('div', { class: 'jy-sign-add' }, [
			el('button', { type: 'button', class: 'btn btn-secondary btn-sm', text: 'Add a signer', disabled: full, on: { click: function () { addSigner('signer'); } } }),
			el('button', { type: 'button', class: 'btn btn-outline btn-sm', text: 'Add a copy recipient', disabled: full, on: { click: function () { addSigner('copy'); } } })
		]));
		paintBoxes();
	}

	function addSigner(role) {
		var orders = S.signers.filter(function (s) { return s.role === 'signer'; }).map(function (s) { return s.order; });
		var person = { key: newKey('s'), role: role, name: '', email: '', order: S.in_order && orders.length ? Math.max.apply(null, orders) + 1 : 1, status: 'waiting' };
		S.signers.push(person);
		if (role === 'signer') {
			activeSigner = person.key;
		}
		changed();
		renderPeople();
		renderTools();
		var rows = peopleEl.querySelectorAll('.jy-sign-person');
		var last = rows[rows.length - 1];
		if (last) {
			last.querySelector('input').focus();
		}
	}

	function removeSigner(key) {
		var boxes = S.fields.filter(function (f) { return f.signer === key; });
		var person = signerByKey(key);
		if (boxes.length && !window.confirm('Remove ' + (person.name || 'this signer') + ' and their ' + boxes.length + (boxes.length === 1 ? ' box?' : ' boxes?'))) {
			return;
		}
		boxes.forEach(function (f) { dropBox(f.key); });
		S.signers = S.signers.filter(function (s) { return s.key !== key; });
		changed();
		renderPeople();
		renderTools();
		renderBoxPanel();
	}

	function renderTools() {
		clear(toolsEl);
		var person = signerByKey(activeSigner);
		if (!person) {
			toolsEl.appendChild(el('p', { class: 'jy-sign-hint', text: 'Add a signer, then place their boxes on the document.' }));
			armed = null;
			showHint();
			return;
		}
		toolsEl.appendChild(el('p', { class: 'jy-sign-hint', text: S.only_signer ? 'Pick a box, then click the document where it goes:' : 'Boxes for ' + (person.name || 'this signer') + ':' }));
		var bar = el('div', { class: 'jy-sign-toolbar' });
		KINDS.forEach(function (k) {
			bar.appendChild(el('button', {
				type: 'button', class: 'btn btn-sm ' + (armed === k.kind ? 'btn-primary' : 'btn-secondary'), text: k.label,
				'aria-pressed': armed === k.kind ? 'true' : 'false',
				on: { click: function () { armed = armed === k.kind ? null : k.kind; renderTools(); } }
			}));
		});
		toolsEl.appendChild(bar);
		showHint();
	}

	function showHint() {
		hintEl.textContent = armed ? 'Click the document where the ' + kindInfo(armed).label.toLowerCase() + ' box goes. Esc cancels.' : '';
		pagesEl.classList.toggle('is-armed', !!armed);
	}

	function renderBoxPanel() {
		clear(boxPanel);
		var f = fieldByKey(selected);
		if (!f) {
			return;
		}
		var person = signerByKey(f.signer);
		boxPanel.appendChild(el('h3', { text: kindInfo(f.kind).label + ' box' }));
		boxPanel.appendChild(el('p', { class: 'jy-sign-hint', text: S.only_signer ? 'Page ' + f.page + '.' : 'For ' + ((person && person.name) || 'a signer') + ', page ' + f.page + '.' }));
		var signers = S.signers.filter(function (s) { return s.role === 'signer'; });
		if (signers.length > 1) {
			var pick = el('select', { class: 'form-control', 'aria-label': 'Signer' });
			signers.forEach(function (s, i) {
				var option = el('option', { value: s.key, text: s.name || 'Signer ' + (i + 1) });
				option.selected = s.key === f.signer;
				pick.appendChild(option);
			});
			pick.addEventListener('change', function () { f.signer = pick.value; changed(); paintBoxes(); renderBoxPanel(); });
			boxPanel.appendChild(labelled('Filled by', pick));
		}
		var dated = f.kind === 'date' || f.kind === 'datetime';      // the site fills these in, always
		if (f.kind !== 'signature' && f.kind !== 'initials' && !dated) {
			boxPanel.appendChild(check('Required', f.required, function (v) { f.required = v; changed(); paintBoxes(); }));
		}
		if (f.kind === 'text') {
			boxPanel.appendChild(labelled('Hint shown in the empty box', input(f.label, { maxlength: 80 }, function (v) { f.label = v; changed(); paintBoxes(); })));
		}
		if (f.kind === 'text' || f.kind === 'name' || dated) {
			boxPanel.appendChild(labelled('Text size (points)', input(f.size, { type: 'number', min: limits.size_min, max: limits.size_max }, function (v) {
				f.size = Math.max(limits.size_min, Math.min(limits.size_max, parseInt(v, 10) || 10));
				changed();
				paintBoxes();
			})));
		}
		boxPanel.appendChild(el('button', {
			type: 'button', class: 'btn btn-danger-soft btn-sm', text: 'Remove this box',
			on: { click: function () { dropBox(f.key); changed(); renderBoxPanel(); } }
		}));
	}

	// ---- boxes on pages ----------------------------------------------------

	function place(node, f) {
		var page = S.pages[f.page - 1];
		node.style.left = (f.x / page.width * 100) + '%';
		node.style.top = (f.y / page.height * 100) + '%';
		node.style.width = (f.w / page.width * 100) + '%';
		node.style.height = (f.h / page.height * 100) + '%';
	}

	function paintBox(f) {
		var node = boxEls[f.key];
		var host = pageEls[f.page];
		if (!host) {
			return;
		}
		if (!node) {
			node = el('div', { class: 'jy-sign-box', tabindex: 0, 'data-key': f.key }, [
				el('span', { class: 'jy-sign-box-label' }),
				el('span', { class: 'jy-sign-box-grip', 'aria-hidden': 'true' })
			]);
			node.addEventListener('pointerdown', startDrag);
			node.addEventListener('focus', function () { select(node.getAttribute('data-key')); });
			boxEls[f.key] = node;
		}
		if (node.parentNode !== host) {
			host.appendChild(node);
		}
		place(node, f);
		var person = signerByKey(f.signer);
		var colour = colourOf(f.signer);
		node.style.borderColor = colour;
		node.style.background = colour + '22';
		node.style.color = colour;
		node.classList.toggle('is-selected', f.key === selected);
		node.classList.toggle('is-optional', !f.required);
		var words = f.kind === 'text' && f.label ? f.label : kindInfo(f.kind).label;
		node.firstChild.textContent = f.kind === 'checkbox' ? '' : words;
		node.setAttribute('aria-label', kindInfo(f.kind).label + ' box for ' + ((person && person.name) || 'a signer') + ', page ' + f.page);
	}

	function paintBoxes() {
		S.fields.forEach(paintBox);
	}

	function dropBox(key) {
		S.fields = S.fields.filter(function (f) { return f.key !== key; });
		if (boxEls[key]) {
			if (boxEls[key].parentNode) {
				boxEls[key].parentNode.removeChild(boxEls[key]);
			}
			delete boxEls[key];
		}
		if (selected === key) {
			selected = null;
		}
	}

	function select(key) {
		if (selected === key) {
			return;
		}
		selected = key;
		paintBoxes();
		renderBoxPanel();
	}

	function clamp(f) {
		var page = S.pages[f.page - 1];
		var ratio = RATIO[f.kind];
		f.w = Math.max(f.kind === 'signature' ? 60 : (f.kind === 'initials' ? 30 : (f.kind === 'checkbox' ? 10 : 24)), Math.min(page.width, f.w));
		if (f.kind === 'checkbox') {
			f.w = Math.min(40, f.w);
		}
		f.h = ratio ? f.w / ratio : Math.max(10, Math.min(page.height, f.h));
		if (f.h > page.height) {
			f.h = page.height;
			if (ratio) {
				f.w = f.h * ratio;
			}
		}
		f.x = Math.max(0, Math.min(page.width - f.w, f.x));
		f.y = Math.max(0, Math.min(page.height - f.h, f.y));
		['x', 'y', 'w', 'h'].forEach(function (n) { f[n] = Math.round(f[n] * 100) / 100; });
	}

	function startDrag(event) {
		if (event.button !== undefined && event.button !== 0) {
			return;
		}
		var node = event.currentTarget;
		var f = fieldByKey(node.getAttribute('data-key'));
		if (!f || armed) {
			return;
		}
		event.preventDefault();
		node.focus();
		select(f.key);
		var resizing = event.target.classList.contains('jy-sign-box-grip');
		var host = pageEls[f.page];
		var scale = S.pages[f.page - 1].width / host.clientWidth;   // points per CSS pixel
		var start = { px: event.clientX, py: event.clientY, x: f.x, y: f.y, w: f.w, h: f.h };
		var moved = false;
		node.setPointerCapture(event.pointerId);

		function move(e) {
			var dx = (e.clientX - start.px) * scale;
			var dy = (e.clientY - start.py) * scale;
			if (!moved && Math.abs(dx) + Math.abs(dy) < 1.5) {
				return;
			}
			moved = true;
			if (resizing) {
				f.w = start.w + dx;
				f.h = start.h + dy;
			} else {
				f.x = start.x + dx;
				f.y = start.y + dy;
			}
			clamp(f);
			place(node, f);
		}
		function up(e) {
			node.releasePointerCapture(e.pointerId);
			node.removeEventListener('pointermove', move);
			node.removeEventListener('pointerup', up);
			node.removeEventListener('pointercancel', up);
			if (moved) {
				changed();
			}
		}
		node.addEventListener('pointermove', move);
		node.addEventListener('pointerup', up);
		node.addEventListener('pointercancel', up);
	}

	function pageClicked(event, number) {
		if (event.target.closest('.jy-sign-box')) {
			return;
		}
		if (!armed) {
			select(null);
			return;
		}
		if (!signerByKey(activeSigner)) {
			return;
		}
		if (S.fields.length >= limits.boxes) {
			say('A request has at most ' + limits.boxes + ' boxes.', true);
			return;
		}
		var host = pageEls[number];
		var rect = host.getBoundingClientRect();
		var page = S.pages[number - 1];
		var info = kindInfo(armed);
		var f = {
			key: newKey('f'), signer: activeSigner, kind: armed, page: number,
			x: (event.clientX - rect.left) / rect.width * page.width - info.w / 2,
			y: (event.clientY - rect.top) / rect.height * page.height - info.h / 2,
			w: info.w, h: info.h, required: true, label: '', size: 10
		};
		clamp(f);
		S.fields.push(f);
		armed = null;
		renderTools();
		paintBox(f);
		select(f.key);
		changed();
	}

	document.addEventListener('keydown', function (event) {
		if (event.key === 'Escape' && armed) {
			armed = null;
			renderTools();
			return;
		}
		var f = fieldByKey(selected);
		if (!f || !document.activeElement || !document.activeElement.classList.contains('jy-sign-box')) {
			return;
		}
		var step = event.shiftKey ? 10 : 1;
		var moves = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] };
		if (event.key === 'Delete' || event.key === 'Backspace') {
			event.preventDefault();
			dropBox(f.key);
			changed();
			renderBoxPanel();
		} else if (moves[event.key]) {
			event.preventDefault();
			f.x += moves[event.key][0];
			f.y += moves[event.key][1];
			clamp(f);
			place(boxEls[f.key], f);
			changed();
		}
	});

	// ---- the only signer ---------------------------------------------------

	/**
	 * Everyone else comes off the draft, and every box becomes the signed-in
	 * admin's. Their passkey confirms unless they have none, or unticked it
	 * on this draft before.
	 */
	function takeAllBoxes() {
		var me = S.signers.filter(isMe)[0];
		var mine = me || S.signers[0] || { key: newKey('s'), status: 'waiting' };
		var unticked = S.only_signer && me && !me.passkey;
		mine.role = 'signer';
		mine.name = boot.me.name;
		mine.email = boot.me.email;
		mine.order = 1;
		mine.passkey = boot.me.passkey && !unticked;
		S.signers = [mine];
		S.fields.forEach(function (f) { f.signer = mine.key; });
		activeSigner = mine.key;
	}

	function isMe(person) {
		return person.role === 'signer' && person.email.trim().toLowerCase() === boot.me.email;
	}

	function setOnlySigner(on) {
		if (on) {
			var others = S.signers.filter(function (s) { return !isMe(s) && (s.name || s.email); });
			if (others.length && !window.confirm('Take ' + others.map(function (s) { return s.name || s.email; }).join(', ') + ' off this document? Their boxes stay, and become yours.')) {
				onlySignerBox.checked = false;
				return;
			}
			takeAllBoxes();
		}
		S.only_signer = on;
		changed();
		showMode();
		renderPeople();
		renderTools();
		renderBoxPanel();
	}

	/** Whether the only signer's own passkey signs too: asked only of an admin who has one. */
	function renderMyPasskey() {
		clear(myPasskey);
		if (!S.only_signer || !boot.me.passkey) {
			return;
		}
		myPasskey.appendChild(check('Confirm with my passkey', S.signers[0].passkey, function (v) { S.signers[0].passkey = v; changed(); }));
		myPasskey.appendChild(el('p', { class: 'jy-sign-hint', text: 'Your fingerprint, face or PIN signs this exact document, with a key this site never holds.' }));
	}

	/** Show what the draft needs: everything for sending, or only the boxes for an only signer. */
	function showMode() {
		peopleSection.hidden = S.only_signer;
		optionsSection.hidden = S.only_signer;
		renderMyPasskey();
		titleWords.textContent = S.only_signer ? 'Title' : 'Title, shown to signers';
		goButton.textContent = S.only_signer ? 'Sign now' : 'Send…';
		clear(sendPanel);
	}

	// ---- sending -----------------------------------------------------------

	function openSend() {
		clear(sendPanel);
		sendPanel.appendChild(el('p', { class: 'jy-sign-hint', text: 'Checking…' }));
		if (S.only_signer) {
			dirty = true;      // the draft may be another admin's: what is on this screen is what gets signed
		}
		save().then(function (saved) {
			if (!saved) {
				clear(sendPanel);
				return null;
			}
			return api.post('sign/request_send', { request_id: S.id });
		}).then(function (answer) {
			if (!answer) {
				return;
			}
			clear(sendPanel);
			if (answer.problems.length) {
				sendPanel.appendChild(el('p', { class: 'jy-sign-problem', text: S.only_signer ? 'Before you can sign:' : 'Before this can be sent:' }));
				sendPanel.appendChild(el('ul', { class: 'jy-sign-problems' }, answer.problems.map(function (text) { return el('li', { text: text }); })));
				return;
			}
			if (answer.sign_url) {
				window.location.href = answer.sign_url;
				return;
			}
			var signers = S.signers.filter(function (s) { return s.role === 'signer'; });
			sendPanel.appendChild(el('p', { text: 'This will email ' + (signers.length === 1 ? 'the signer' : (S.in_order ? 'the first signers' : 'all ' + signers.length + ' signers')) + ' a private link. After sending, the document and its boxes cannot be changed.' }));
			answer.notes.forEach(function (text) { sendPanel.appendChild(el('p', { class: 'jy-sign-note', text: text })); });
			sendPanel.appendChild(el('p', { class: 'jy-sign-note', text: boot.not_for }));
			var go = el('button', { type: 'button', class: 'btn btn-primary', text: 'Send now' });
			go.addEventListener('click', function () {
				go.disabled = true;
				api.post('sign/request_send', { request_id: S.id, confirm: 1 }).then(function (sent) {
					dirty = false;
					window.location.href = sent.view_url;
				}).catch(function (error) {
					go.disabled = false;
					sendPanel.appendChild(el('p', { class: 'jy-sign-problem', text: (error && error.message) || 'It could not be sent.' }));
				});
			});
			sendPanel.appendChild(el('div', { class: 'jy-sign-add' }, [go,
				el('button', { type: 'button', class: 'btn btn-ghost', text: 'Not yet', on: { click: function () { clear(sendPanel); } } })]));
		}).catch(function (error) {
			clear(sendPanel);
			sendPanel.appendChild(el('p', { class: 'jy-sign-problem', text: (error && error.message) || 'The check could not be made.' }));
		});
	}

	// ---- the page ----------------------------------------------------------

	var side = el('div', { class: 'jy-sign-side' });
	S.warnings.forEach(function (text) { side.appendChild(el('p', { class: 'jy-sign-note', text: text })); });
	var titleField = labelled('Title', input(S.title, { maxlength: 200 }, function (v) { S.title = v; changed(); }));
	var titleWords = titleField.firstChild;
	side.appendChild(titleField);
	var onlySigner = check('I am the only signer', S.only_signer, setOnlySigner);
	var onlySignerBox = onlySigner.firstChild;
	side.appendChild(onlySigner);
	var myPasskey = el('div', { class: 'jy-sign-mypasskey' });
	side.appendChild(myPasskey);
	var peopleSection = el('div');
	var note = el('textarea', { class: 'form-control', rows: 3, maxlength: 2000 });
	note.value = S.message;
	note.addEventListener('input', function () { S.message = note.value; changed(); });
	peopleSection.appendChild(labelled('Note in the invitation (optional)', note));
	peopleSection.appendChild(el('h3', { text: 'Who signs' }));
	peopleSection.appendChild(peopleEl);
	peopleSection.appendChild(check('Sign in order, one group at a time', S.in_order, function (v) { S.in_order = v; changed(); renderPeople(); }));
	side.appendChild(peopleSection);
	side.appendChild(el('h3', { text: 'Boxes' }));
	side.appendChild(toolsEl);
	side.appendChild(boxPanel);
	var optionsSection = el('div', {}, [el('h3', { text: 'Options' })]);
	optionsSection.appendChild(labelled('Days until it expires', input(S.expire_days, { type: 'number', min: 1, max: limits.expire_days }, function (v) {
		S.expire_days = Math.max(1, Math.min(limits.expire_days, parseInt(v, 10) || 1));
		changed();
	})));
	optionsSection.appendChild(labelled('Remind every (days, 0 for never)', input(S.remind_days, { type: 'number', min: 0, max: limits.expire_days }, function (v) {
		S.remind_days = Math.max(0, Math.min(limits.expire_days, parseInt(v, 10) || 0));
		changed();
	})));
	side.appendChild(optionsSection);
	var goButton = el('button', { type: 'button', class: 'btn btn-primary', on: { click: openSend } });
	side.appendChild(el('div', { class: 'jy-sign-actions' }, [goButton, statusEl]));
	side.appendChild(sendPanel);

	var main = el('div', { class: 'jy-sign-main' }, [hintEl, pagesEl]);
	root.appendChild(main);
	root.appendChild(side);

	if (S.only_signer) {
		takeAllBoxes();      // whoever opens the draft is the one who signs it
	}
	showMode();
	renderPeople();
	renderTools();
	say('All changes saved');

	var loading = el('p', { class: 'jy-sign-hint', text: 'Loading the document…' });
	pagesEl.appendChild(loading);
	window.JoineryPdfPages.open(boot.file_url).then(function (doc) {
		pagesEl.removeChild(loading);
		return doc.mount(pagesEl, {
			sizes: S.pages,
			onPage: function (box, number) {
				pageEls[number] = box;
				box.appendChild(el('span', { class: 'jy-sign-pageno', text: 'Page ' + number + ' of ' + S.pages.length }));
				box.addEventListener('click', function (event) { pageClicked(event, number); });
			}
		}).then(function (view) {
			paintBoxes();
			var resizeTimer = null;
			window.addEventListener('resize', function () {
				clearTimeout(resizeTimer);
				resizeTimer = setTimeout(function () { view.redraw(); }, 200);
			});
		});
	}).catch(function (error) {
		loading.textContent = 'The document could not be shown: ' + ((error && error.message) || 'unknown error');
		loading.classList.add('jy-sign-problem');
	});
})();
