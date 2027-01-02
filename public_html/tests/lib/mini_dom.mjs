/**
 * A page small enough to run a browser script on under Node: elements that nest,
 * selectors, events that pass down and bubble up, focus. For a script gate
 * (plugins/boards/tests/boards_page.mjs is an example); real browsers are checked by hand.
 *
 * miniDom() gives { window, document, el }. el('p', { id: 'x', hidden: true }, ['text', child])
 * makes an element, as the page's PHP would have drawn it.
 *
 * What it does not do: layout (every size is 0), styles, HTML given as a string
 * (innerHTML keeps the string and draws nothing), or a form's own submit.
 *
 * @version 1.0
 */

class Ev {
	constructor(type, init) { Object.assign(this, { type, bubbles: true, key: '', defaultPrevented: false, stopped: false, target: null, currentTarget: null }, init || {}); }
	preventDefault() { this.defaultPrevented = true; }
	stopPropagation() { this.stopped = true; }
	stopImmediatePropagation() { this.stopped = true; }
}

class Target {
	constructor() { this.heard = []; }
	addEventListener(type, fn, how) { this.heard.push({ type, fn, capture: how === true || !!(how && how.capture) }); }
	removeEventListener(type, fn) { this.heard = this.heard.filter((h) => h.type !== type || h.fn !== fn); }
	hear(event, capture) {
		event.currentTarget = this;
		this.heard.slice().forEach((h) => { if (h.type === event.type && h.capture === capture) { h.fn.call(this, event); } });
	}
	dispatchEvent(event) {
		event.target = event.target || this;
		const path = [];
		for (let n = this; n; n = n.parentNode || (n.nodeType === 9 ? n.defaultView : null)) { path.push(n); }
		for (const n of path.slice().reverse()) { n.hear(event, true); if (event.stopped) { return !event.defaultPrevented; } }
		for (const n of event.bubbles ? path : [this]) { n.hear(event, false); if (event.stopped) { break; } }
		return !event.defaultPrevented;
	}
}

class Node extends Target {
	constructor(doc, nodeType) { super(); this.ownerDocument = doc; this.nodeType = nodeType; this.childNodes = []; this.parentNode = null; }
	get firstChild() { return this.childNodes[0] || null; }
	get lastChild() { return this.childNodes[this.childNodes.length - 1] || null; }
	get children() { return this.childNodes.filter((n) => n.nodeType === 1); }
	get parentElement() { return this.parentNode && this.parentNode.nodeType === 1 ? this.parentNode : null; }
	get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
	set textContent(text) { this.childNodes.slice().forEach((n) => this.removeChild(n)); if (text !== '' && text !== null) { this.appendChild(this.ownerDocument.createTextNode(text)); } }
	contains(node) { for (let n = node; n; n = n.parentNode) { if (n === this) { return true; } } return false; }
	insertBefore(node, before) {
		if (node.parentNode) { node.parentNode.removeChild(node); }
		const at = before ? this.childNodes.indexOf(before) : this.childNodes.length;
		this.childNodes.splice(at, 0, node);
		node.parentNode = this;
		return node;
	}
	appendChild(node) { return this.insertBefore(node, null); }
	removeChild(node) {
		const doc = this.nodeType === 9 ? this : this.ownerDocument;
		if (node.contains(doc.activeElement)) { doc.activeElement = doc.body; }
		this.childNodes.splice(this.childNodes.indexOf(node), 1);
		node.parentNode = null;
		return node;
	}
	querySelectorAll(selector) {
		const found = [];
		const walk = (n) => n.children.forEach((c) => { if (c.matches(selector)) { found.push(c); } walk(c); });
		walk(this);
		return found;
	}
	querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
}

class Text extends Node {
	constructor(doc, text) { super(doc, 3); this.data = String(text); }
	get textContent() { return this.data; }
}

/** One part of a selector with no spaces in it: button.big[type="x"]:not([hidden]). */
function matchesPart(el, part) {
	const parts = part.match(/:not\([^)]*\)|\[[^\]]*\]|[.#]?[\w-]+|\*/g) || [];
	return parts.every((p) => {
		if (p === '*') { return true; }
		if (p.startsWith(':not(')) { return !matchesPart(el, p.slice(5, -1)); }
		if (p[0] === '.') { return el.classList.contains(p.slice(1)); }
		if (p[0] === '#') { return el.id === p.slice(1); }
		if (p[0] === '[') {
			const [, name, , value] = /^\[([\w-]+)(="?([^"\]]*)"?)?\]$/.exec(p);
			return value === undefined ? el.hasAttribute(name) : el.getAttribute(name) === value;
		}
		return el.tagName === p.toUpperCase();
	});
}

const dataName = (k) => 'data-' + k.replace(/[A-Z]/g, (c) => '-' + c.toLowerCase());

class Element extends Node {
	constructor(doc, tag) {
		super(doc, 1);
		this.tagName = tag.toUpperCase();
		this.attrs = {};
		this.style = {};
		this.scrollTop = this.scrollLeft = this.scrollHeight = this.scrollWidth = 0;
		this.html = '';
		const el = this;
		this.dataset = new Proxy({}, {
			get: (t, k) => (typeof k === 'string' && el.hasAttribute(dataName(k)) ? el.getAttribute(dataName(k)) : undefined),
			set: (t, k, v) => { el.setAttribute(dataName(k), v); return true; },
		});
		const names = () => (el.attrs.class || '').split(/\s+/).filter(Boolean);
		this.classList = {
			contains: (c) => names().includes(c),
			add: (...c) => { el.attrs.class = [...new Set([...names(), ...c])].join(' '); },
			remove: (...c) => { el.attrs.class = names().filter((n) => !c.includes(n)).join(' '); },
			toggle: (c, on) => { const now = on === undefined ? !names().includes(c) : !!on; el.classList[now ? 'add' : 'remove'](c); return now; },
		};
	}
	hasAttribute(k) { return k in this.attrs; }
	getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
	setAttribute(k, v) { this.attrs[k] = String(v); }
	removeAttribute(k) { delete this.attrs[k]; }
	get id() { return this.attrs.id || ''; }
	set id(v) { this.attrs.id = v; }
	get className() { return this.attrs.class || ''; }
	set className(v) { this.attrs.class = v; }
	get innerHTML() { return this.html; }
	set innerHTML(html) { this.textContent = ''; this.html = html; }
	get value() {
		if (this.tagName === 'SELECT') {
			const options = this.querySelectorAll('option');
			const chosen = options.find((o) => o.selected) || options[0];
			return this.chosen !== undefined && options.some((o) => o.value === this.chosen) ? this.chosen : (chosen ? chosen.value : '');
		}
		return this.typed !== undefined ? this.typed : (this.attrs.value || '');
	}
	set value(v) {
		if (this.tagName === 'SELECT') { this.chosen = String(v); return; }
		this.typed = String(v);
		this.selectionStart = this.selectionEnd = this.typed.length;
	}
	get nextElementSibling() { const s = this.parentNode ? this.parentNode.children : []; return s[s.indexOf(this) + 1] || null; }
	get previousElementSibling() { const s = this.parentNode ? this.parentNode.children : []; return s[s.indexOf(this) - 1] || null; }
	matches(selector) {
		// Commas and spaces divide a selector, except inside [ ].
		return selector.match(/(?:\[[^\]]*\]|[^,[])+/g).some((one) => {
			const parts = one.trim().match(/(?:\[[^\]]*\]|[^\s[])+/g);
			if (!matchesPart(this, parts.pop())) { return false; }
			let up = this.parentElement;
			while (parts.length) {
				while (up && !matchesPart(up, parts[parts.length - 1])) { up = up.parentElement; }
				if (!up) { return false; }
				parts.pop();
				up = up.parentElement;
			}
			return true;
		});
	}
	closest(selector) { for (let n = this; n; n = n.parentElement) { if (n.matches(selector)) { return n; } } return null; }
	remove() { if (this.parentNode) { this.parentNode.removeChild(this); } }
	replaceWith(node) { this.parentNode.insertBefore(node, this); this.remove(); }
	focus() {
		const doc = this.ownerDocument;
		if (doc.activeElement === this || this.disabled || !doc.contains(this)) { return; }
		const was = doc.activeElement;
		doc.activeElement = this;
		if (was && was !== doc.body) { was.dispatchEvent(new Ev('blur', { bubbles: false })); was.dispatchEvent(new Ev('focusout')); }
		this.dispatchEvent(new Ev('focus', { bubbles: false }));
	}
	blur() { if (this.ownerDocument.activeElement === this) { this.ownerDocument.activeElement = this.ownerDocument.body; this.dispatchEvent(new Ev('blur', { bubbles: false })); } }
	select() {}
	setSelectionRange(from, to) { this.selectionStart = from; this.selectionEnd = to; }
	scrollIntoView() {}
	getBoundingClientRect() { return { top: 0, left: 0, right: 0, bottom: 0, width: 0, height: 0 }; }
	showModal() { this.setAttribute('open', ''); }
	close() { this.removeAttribute('open'); }
	/** A press of the button or link; a disabled one does nothing. */
	click() { if (!this.disabled) { this.dispatchEvent(new Ev('click')); } }
	/** A key pressed here; Space presses a button unless something took the key. */
	press(key, more) {
		const event = new Ev('keydown', Object.assign({ key }, more || {}));
		this.dispatchEvent(event);
		if (key === ' ' && this.tagName === 'BUTTON' && !event.defaultPrevented) { this.click(); }
		return event;
	}
	/** Typed at the end of a box, as a person would. */
	type(text) { if (this.disabled || this.readOnly) { return; } this.value = this.value + text; this.dispatchEvent(new Ev('input')); }
}
// Yes/no attributes that are also properties.
['hidden', 'disabled', 'checked', 'readOnly', 'selected', 'open'].forEach((name) => {
	const attr = name.toLowerCase();
	Object.defineProperty(Element.prototype, name, {
		get() { return this.hasAttribute(attr); },
		set(on) { if (on) { this.setAttribute(attr, ''); } else { this.removeAttribute(attr); } },
	});
});

export function miniDom(url) {
	const document = new Node(null, 9);
	document.createElement = (tag) => new Element(document, tag);
	document.createElementNS = (ns, tag) => new Element(document, tag);
	document.createTextNode = (text) => new Text(document, text);
	document.getElementById = (id) => document.querySelector('#' + id);
	document.readyState = 'complete';
	document.title = '';
	document.body = document.createElement('body');
	document.activeElement = document.body;
	document.appendChild(document.body);

	const window = new Target();
	window.document = document;
	document.defaultView = window;
	window.location = { href: url || 'https://site.test/', reloads: 0, reload() { this.reloads++; } };
	Object.defineProperties(window.location, {
		origin: { get() { return new URL(this.href).origin; } },
		search: { get() { return new URL(this.href).search; } },
		hash: { get() { return new URL(this.href).hash; } },
	});
	window.history = {
		state: null,
		pushState(state, title, to) { this.state = state; if (to) { window.location.href = new URL(to, window.location.href).href; } },
		replaceState(state, title, to) { this.pushState(state, title, to); },
		back() { this.state = null; },
	};

	const el = (tag, attrs, children) => {
		const node = document.createElement(tag);
		Object.entries(attrs || {}).forEach(([k, v]) => { if (v !== false && v !== null) { node.setAttribute(k, v === true ? '' : v); } });
		(children || []).forEach((c) => node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c));
		return node;
	};
	return { window, document, el, Event: Ev };
}

/** A stand-in's joineryApi.listed(): the action a script's list holds by that name. */
export const listed = (list, name) => { name = String(name || '').split('/action/').pop().split('?')[0]; return name in list ? name : ''; };

/** The usual test helpers: check() counts, finish() sets the exit code, settle() lets promises run. */
export function gate() {
	let failed = 0;
	return {
		check(ok, label, detail) {
			console.log((ok ? 'PASS: ' : 'FAIL: ') + label + (ok || detail === undefined ? '' : ' -- ' + JSON.stringify(detail)));
			if (!ok) { failed++; }
		},
		async settle() { for (let i = 0; i < 20; i++) { await new Promise((r) => setImmediate(r)); } },
		finish() { console.log(failed ? failed + ' failed' : 'all passed'); process.exit(failed ? 1 : 0); },
	};
}
