/**
 * text-editor.js - edit a Drive text file in the page.
 *
 * The preview window's other half (file-preview.js), in the same frame: the
 * pencil on a text file opens its exact text to change. Markdown opens in the
 * Markdown editor (joinery-editor.js), everything else in a plain box. The box
 * is a textarea either way, so the file is never read as a page and nothing in
 * it runs.
 *
 *   JoineryTextEditor.open(file)  -> {close}
 *     file.id, file.name   the Drive file
 *     file.editor          'markdown' or 'text' (FilePreview::editorForFile, or
 *                          JoineryDocText.editorFor for a name only the browser knows)
 *     file.sealed          its owner's vault opens it on the server (Private)
 *     file.device          for a file opened in this browser (Fortress):
 *         scope            the vault scope that holds its key
 *         open(item)       a promise of its bytes, from its drive_stat entry
 *         seal(item, blob) a promise of {body, complete}: the encrypted bytes and
 *                          the fields drive_upload_complete takes with them
 *         unlock()         a promise that settles once the scope is open
 *     file.onClose(saved)  called once, when the window goes; saved says whether
 *                          anything was
 *
 * A button carrying data-jy-text-edit (FilePreview::buttons()) opens the editor
 * for the file its JSON describes, and reloads the page after a save.
 *
 * WHAT A SAVE CHANGES. Only what was typed. A textarea gives every line ending
 * back as \n, so the file's own endings are kept beside its lines and put back:
 * a line not touched keeps the ending it had, a new one gets the ending the
 * file uses most. A byte-order mark goes back too. A file that is not UTF-8
 * text is refused, since writing it back would change what was not touched.
 *
 * WHAT A SAVE OVERWRITES. Nothing the person did not see. The save names the
 * content it was based on (base_sha256), and the server refuses it when the
 * file holds other content by then. The text stays in the window, and a second
 * press, now labelled so, puts it on top. A save is a new version.
 *
 * WHEN THE VAULT LOCKS. An unchanged file's window closes. Unsaved changes are
 * taken off the page and held in this tab until the vault opens again, or the
 * person discards them.
 *
 * A Fortress file's text leaves this browser encrypted or not at all: its
 * Markdown has no Preview, which the server renders, and a save is refused if
 * the file has become one the server can read.
 *
 * Needs file-preview.js (the window's look, and told()), drive-upload.js, and
 * the field templates FilePreview::editorTags() writes.
 *
 * @version 1.0.0
 */
(function () {
	'use strict';

	// ---- the bytes and the text ----------------------------------------------

	function told(message) { return window.JoineryFilePreview.told(message); }

	/** The lines of a text, each with the ending it had; the last one has ''. */
	function linesOf(text) {
		var lines = [], ends = [], from = 0, m, find = /\r\n|\n|\r/g;
		while ((m = find.exec(text))) {
			lines.push(text.slice(from, m.index));
			ends.push(m[0]);
			from = find.lastIndex;
		}
		lines.push(text.slice(from));
		ends.push('');
		return { lines: lines, ends: ends };
	}

	/**
	 * A file's bytes as text to edit: {text, bom, lines, ends, usual}, text with
	 * \n for every line ending, as a textarea holds it. Throws when they are not
	 * UTF-8 text.
	 */
	function read(bytes) {
		var bom = bytes.length >= 3 && bytes[0] === 0xEF && bytes[1] === 0xBB && bytes[2] === 0xBF;
		var text;
		try {
			text = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(bom ? bytes.subarray(3) : bytes);
		} catch (e) {
			throw told('This file is not UTF-8 text, so it cannot be edited here without changing it. Download it to edit it.');
		}
		if (text.indexOf('\u0000') !== -1) {
			throw told('This file is not text, so it cannot be edited here. Download it to open it.');
		}
		var doc = linesOf(text), count = {}, usual = '\n';
		doc.ends.forEach(function (end) { if (end) count[end] = (count[end] || 0) + 1; });
		Object.keys(count).forEach(function (end) { if (count[end] > (count[usual] || 0)) usual = end; });
		return { text: doc.lines.join('\n'), bom: bom, lines: doc.lines, ends: doc.ends, usual: usual };
	}

	/** The bytes to save for a text the person made out of `doc` (read()). */
	function write(doc, text) {
		var lines = text.split('\n');
		var was = doc.lines.length, now = lines.length, least = Math.min(was, now);
		var head = 0, tail = 0;
		while (head < least && doc.lines[head] === lines[head]) head++;
		while (tail < least - head && doc.lines[was - 1 - tail] === lines[now - 1 - tail]) tail++;
		var out = lines.map(function (line, i) {
			if (i === now - 1) return line;
			var own = i < head ? doc.ends[i] : (i >= now - tail ? doc.ends[was - (now - i)] : '');
			return line + (own || doc.usual);
		}).join('');
		return new TextEncoder().encode((doc.bom ? '\uFEFF' : '') + out);
	}

	// ---- the file on the server ------------------------------------------------

	/** The file as Drive has it now. */
	async function stat(id) {
		var r = await joineryApi.post('drive_stat', { entities: [{ entity_type: 'file', entity_id: id }], urls: true });
		var item = (r.items || [])[0];
		if (!item) throw told('This file is no longer here, or is no longer shared with you.');
		if (item.deleted) throw told('This file is in the trash. Restore it to edit it.');
		return item;
	}

	/** Which content that is: its stored hash, or its place in the change feed where none is recorded. */
	function headOf(item) { return item.content_sha256 || 'change ' + item.head_change_id; }

	/** Make a call; where a shut vault refuses it, ask for the vault once and make it again. */
	async function withVault(call, say, meanwhile, otherwise) {
		try {
			return await call();
		} catch (e) {
			if (!e.locked && !(e.data && e.data.reason === 'vault_needed')) throw e;
		}
		say('Your vault is locked. Unlocking…');
		if (!window.JoineryVaultLock || !(await JoineryVaultLock.unlock())) {
			throw told(otherwise);
		}
		say(meanwhile);
		return call();
	}

	/** A file's bytes from the server, held to what it says they are. */
	async function fetchBytes(item) {
		var res = await fetch(item.download_url, { credentials: 'same-origin', cache: 'no-store' });
		if (res.status === 423) {
			var shut = told('Your vault is locked, so this file stays closed.');
			shut.locked = true;
			throw shut;
		}
		if (!res.ok) throw told('This file could not be fetched.');
		var blob = await res.blob();
		// A Private file's recorded hash is its sealed copy's, so its length is what can be compared.
		var whole = blob.size === Number(item.size);
		if (whole && item.protection_level === 'standard' && item.content_sha256) {
			var sha = await JoineryDriveUpload.sha256Hex(blob);
			whole = !sha || sha === item.content_sha256;
		}
		if (!whole) {
			var cut = told('What came back is not the whole file, so it was not opened. Try again.');
			cut.stale = true;
			throw cut;
		}
		return new Uint8Array(await blob.arrayBuffer());
	}

	// ---- the window ------------------------------------------------------------

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (text != null) e.textContent = text;
		return e;
	}

	function button(label, press, primary) {
		var b = el('button', 'btn ' + (primary ? 'btn-primary' : 'btn-secondary'), label);
		b.type = 'button';
		b.addEventListener('click', press);
		return b;
	}

	function open(file) {
		var device = file.device || null;
		var markdown = file.editor === 'markdown';
		var most = Number((window.joineryPageData && joineryPageData('jy-text-editor-config') || {}).maxBytes) || 2097152;

		var doc = null;        // the file as opened (read())
		var saved = '';        // the text the file holds, as far as this window knows
		var head = null;       // the content that is (headOf())
		var sent = null;       // the hash of the last bytes sent, to know a save whose answer was lost
		var held = null;       // unsaved text taken off the page while the vault is locked
		var over = false;      // the file changed elsewhere, and the person has been told
		var busy = false, closed = false, wrote = false;

		var dlg = el('dialog', 'jy-ui jy-fp jy-te');
		dlg.setAttribute('aria-label', 'Editing ' + file.name);
		dlg.appendChild(el('h3', 'jy-fp-title', file.name));
		var note = el('p', 'jy-fp-note', 'Opening…');
		note.setAttribute('role', 'status');
		dlg.appendChild(note);

		var field = el('div', 'jy-te-field');
		field.appendChild(document.importNode(document.getElementById('jy-text-editor-' + (markdown ? 'markdown' : 'text')).content, true));
		field.hidden = true;
		dlg.appendChild(field);
		var box = field.querySelector('textarea');
		box.setAttribute('aria-label', 'Text of ' + file.name);
		box.setAttribute('autocapitalize', 'off');
		var prose = markdown || /\.(txt|text)$/i.test(file.name);
		// A browser's spelling service may send what it checks, so a Fortress file has none.
		box.spellcheck = prose && !device;
		if (!prose) box.setAttribute('wrap', 'off');

		var ed = field.querySelector('.jy-ed');
		if (ed) {
			ed.setAttribute('data-jy-ed-own-images', '1');
			// The window is the full size already, and only Save and Cancel leave it.
			var drop = ['[data-jy-ed-action="fullscreen"]'];
			// Preview and Split are drawn by the server, which must not see a Fortress file.
			if (device) drop.push('[data-jy-ed-view]');
			drop.forEach(function (which) { ed.querySelectorAll(which).forEach(function (b) { b.remove(); }); });
			if (window.joineryEditor) joineryEditor.init(ed);
		}

		var actions = el('div', 'jy-fp-actions');
		var unlock = button('Unlock', uncover);
		var cancel = button('Cancel', leave);
		var save = button('Save', function () { store(false); }, true);
		unlock.hidden = true;
		[unlock, cancel, save].forEach(function (b) { actions.appendChild(b); });
		dlg.appendChild(actions);

		function say(text) { if (!closed) note.textContent = text; }
		function text() { return held !== null ? held : box.value; }
		function dirty() { return !!doc && text() !== saved; }

		function refresh() {
			var hidden = held !== null;
			field.hidden = !doc || hidden;
			unlock.hidden = !hidden;
			save.hidden = hidden;
			save.disabled = busy || !dirty();
			save.textContent = over ? 'Save mine anyway' : 'Save';
			cancel.textContent = hidden ? 'Discard' : (dirty() ? 'Cancel' : 'Close');
			cancel.disabled = busy;
			box.readOnly = busy;
		}
		box.addEventListener('input', refresh);
		// The Markdown buttons write into the box without always telling it.
		field.addEventListener('click', function () { setTimeout(refresh, 0); });

		// ---- opening

		async function load() {
			for (var again = false; ; again = true) {
				var item = await stat(file.id);
				if (!device && Number(item.size) > most) {
					throw told('This file is too large to edit here. Download it to edit it.');
				}
				if (!device && item.encrypted) throw told('Open this file from Drive to edit it.');
				try {
					var bytes = device ? await device.open(item) : await fetchBytes(item);
					if (bytes.length > most) throw told('This file is too large to edit here. Download it to edit it.');
					return { item: item, bytes: bytes };
				} catch (e) {
					// Saved by someone else between the two answers: once more.
					if (!e.stale || again) throw e;
				}
			}
		}

		function standing() {
			if (!device) return '';
			return 'Opened on this device, and encrypted here before it is saved.'
				+ (markdown ? ' There is no preview: the server would have to read it.' : '');
		}

		withVault(load, say, 'Opening…', 'Your vault is locked, so this file stays closed.').then(function (got) {
			if (closed) return;
			doc = read(got.bytes);
			saved = doc.text;
			head = headOf(got.item);
			box.value = doc.text;
			say(standing());
			refresh();
			box.setSelectionRange(0, 0);
			box.focus();
		}).catch(function (e) { say(e.message || 'This file could not be opened.'); refresh(); });

		// ---- saving

		/** Put the text on the server as a new version; the file's entry as it is after. */
		async function send(blob, item) {
			if (!!item.encrypted !== !!device) {
				throw told(device
					? 'This file is not end-to-end encrypted any more, so nothing was sent. Copy your text, then close this and open the file again.'
					: 'This file is end-to-end encrypted now, so nothing was sent. Copy your text, then close this and open the file again.');
			}
			var body = blob, complete = {};
			if (device) {
				var sealed = await device.seal(item, blob);
				body = sealed.body;
				complete = sealed.complete;
			}
			var based = { base_sha256: item.content_sha256 || '' };
			if (complete.base_metadata_sha256) based.base_metadata_sha256 = complete.base_metadata_sha256;
			sent = await JoineryDriveUpload.sha256Hex(body);
			var init = Object.assign({ file_id: file.id, size_bytes: body.size, mime_type: item.mime || 'application/octet-stream' }, based);
			if (sent) init.sha256 = sent;
			var r = await JoineryDriveUpload.send(body, init, Object.assign({}, complete, based));
			return r.file || stat(file.id);
		}

		async function putNow(blob) {
			for (var renamed = false; ; renamed = true) {
				var item = await stat(file.id);
				var now = headOf(item);
				if (now !== head && now !== sent && !over) {
					var moved = new Error('moved');
					moved.data = { reason: 'head_moved' };
					throw moved;
				}
				// From here the content being replaced is the one just looked at.
				head = now;
				try {
					return await send(blob, item);
				} catch (e) {
					// Its name changed meanwhile, not its content: seal it under the new one.
					if (!(e.data && e.data.reason === 'moved_since') || renamed) throw e;
				}
			}
		}

		async function store(stay) {
			if (busy || !dirty() || held !== null) return;
			busy = true;
			var mine = text();
			var blob = new Blob([write(doc, mine)]);
			say('Saving…');
			refresh();
			try {
				head = headOf(await withVault(function () { return putNow(blob); }, say, 'Saving…',
					'Your vault is still locked, so nothing was saved.'));
				saved = mine;
				wrote = true;
				over = false;
				say('Saved.');
			} catch (e) {
				var reason = e.data && e.data.reason;
				if (reason === 'head_moved' || reason === 'level_changing') {
					over = true;
					say('This file was changed somewhere else while you had it open, so nothing was saved. Your text is still here. '
						+ 'Save mine anyway puts it in place of the other change.');
				} else {
					say((e.message || 'This could not be saved.') + ' Your text is still here.');
				}
			}
			busy = false;
			refresh();
			// Locked while it was on its way: what is saved need not wait for the vault.
			if (!dirty() && (!stay || held !== null)) finish();
		}

		// ---- the vault

		function cover() {
			if (closed || !doc) return;
			if (!dirty()) { if (!busy) finish(); return; }
			if (held !== null) return;
			held = box.value;
			box.value = '';
			var drawn = field.querySelector('.jy-ed-preview');
			if (drawn) drawn.textContent = '';
			say('Your vault is locked. Your unsaved changes are kept in this tab, out of sight, until you unlock it.');
			refresh();
		}

		async function uncover() {
			try {
				if (device) await device.unlock();
				else if (!window.JoineryVaultLock || !(await JoineryVaultLock.unlock())) return;
			} catch (e) {
				if (!/cancel/i.test(e.message || '')) say(e.message);
				return;
			}
			if (closed || held === null) return;
			box.value = held;
			held = null;
			say(over ? 'Unlocked. The file was changed somewhere else, and yours is not saved yet.' : 'Unlocked. Your changes are not saved yet.');
			refresh();
			box.focus();
		}

		function onScope(e) { if (e.detail && e.detail.scope === device.scope) cover(); }

		// ---- leaving

		function onUnload(e) {
			if (!dirty()) return;
			e.preventDefault();
			e.returnValue = '';
		}

		function finish() {
			if (closed) return;
			closed = true;
			window.removeEventListener('beforeunload', onUnload);
			document.removeEventListener('joinery:vault-locked', cover);
			document.removeEventListener('joinery:vault-scope-locked', onScope);
			held = null;
			box.value = '';
			if (dlg.open) dlg.close();
			dlg.remove();
			if (file.onClose) file.onClose(wrote);
		}

		var asking = false;
		async function leave() {
			if (busy || asking) return;
			if (!dirty()) { finish(); return; }
			asking = true;
			var go = await JoineryModal.confirmAsync('Close without saving? What you changed in ' + file.name + ' will be lost.',
				{ confirmLabel: 'Close without saving', cancelLabel: 'Keep editing' });
			asking = false;
			if (go) finish();
		}

		// Escape asks. A second Escape with nothing done between them is not the
		// page's to stop (the event cannot be cancelled): the browser closes the
		// window, and the close below puts it back and asks, in that order, so
		// the question is never left under it.
		dlg.addEventListener('cancel', function (e) {
			if (e.target !== dlg || !e.cancelable) return;
			e.preventDefault();
			leave();
		});
		dlg.addEventListener('close', function (e) {
			if (closed || e.target !== dlg) return;
			if (busy || dirty()) dlg.showModal();
			leave();
		});
		dlg.addEventListener('keydown', function (e) {
			if ((e.ctrlKey || e.metaKey) && !e.altKey && String(e.key).toLowerCase() === 's') {
				e.preventDefault();
				store(true);
			}
		});
		window.addEventListener('beforeunload', onUnload);
		if (device) document.addEventListener('joinery:vault-scope-locked', onScope);
		else if (file.sealed) document.addEventListener('joinery:vault-locked', cover);

		document.body.appendChild(dlg);
		refresh();
		dlg.showModal();
		return { close: finish };
	}

	/** The editor for a file a server-drawn page describes (FilePreview::buttons()): the page shows its size and date, so it is drawn again after a save. */
	function fromPage(d) {
		return open(Object.assign({}, d, { onClose: function (wrote) { if (wrote) window.location.reload(); } }));
	}

	document.addEventListener('click', function (e) {
		var b = e.target.closest ? e.target.closest('[data-jy-text-edit]') : null;
		if (!b) return;
		e.preventDefault();
		fromPage(JSON.parse(b.getAttribute('data-jy-text-edit')));
	});

	window.JoineryTextEditor = { open: open, fromPage: fromPage, read: read, write: write };
})();
