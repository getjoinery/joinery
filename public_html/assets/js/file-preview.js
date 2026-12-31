/**
 * file-preview.js - read a file in the page, without opening it.
 *
 * The one preview window: the mail reader's attachments, Drive's files and the
 * admin Files pages all open it. What it shows is stated in the window, not
 * glossed over:
 *
 *   text   the document's words, written with textContent. Nothing in the file
 *          is rendered, parsed as markup, or fetched. A third of real PDFs and
 *          documents land somewhere other than "here is your text" (scanned,
 *          encrypted, too large), so each outcome has its own sentence.
 *   image  there is no text in a picture to pull out, so this one is decoded,
 *          by the browser's image decoder. The bytes are given an image type
 *          here, so the declared type never decides how they are treated.
 *   pdf    the pages are drawn as pictures by pdf.js in this tab
 *          (JoineryPdfPages): no script, link or form field in the file runs.
 *          Show text reads its words, also here.
 *
 *   JoineryFilePreview.open(file)  -> {close}
 *     file.name, file.size, file.kind   what it is; kind is image, pdf or text
 *     file.bytes(say)      a promise of its bytes (Uint8Array or Blob), for image and pdf
 *     file.text(say)       a promise of {previewable, reason, status, category, text,
 *                          truncated, size_bytes}, for text
 *     file.download        a function, or the address to download it from
 *     file.edit            optional {label, url}: a button to the page that edits it, or
 *                          {label, press}: a function that opens an editor here; the window closes first
 *     file.onDevice        the bytes were opened in this browser: the window says so
 *     file.sealed          its owner's vault opens it: the window closes when the vault locks
 *     file.onClose         called once, when the window goes
 *     say(text) replaces the window's status line while something is under way.
 *     A promise that rejects shows its message.
 *
 *   JoineryFilePreview.serverFile({id, name, size, kind, url, sealed, edit})
 *     the `file` for one this site serves: bytes from its url, words from the
 *     file_text action, each asked again after an unlock when the vault is shut
 *   JoineryFilePreview.kindFor(type, name)
 *     what a file opened in this browser can be shown as here, or null. For a
 *     file the server can read, the server says (FilePreview::kindForFile)
 *   JoineryFilePreview.fetchBytes(url)
 *   JoineryFilePreview.tool(icon, label, name)
 *     an eye or pencil button, as FilePreview::buttons() writes them
 *
 * A button carrying data-jy-preview (FilePreview::buttons()) opens the window
 * for the file its JSON describes.
 *
 * Needs joinery-pdf-pages.js for PDFs, document-text.js for the words of a
 * file opened in this browser, and file-preview.css. FilePreview::tags()
 * writes the tags.
 *
 * @version 1.1.0 - the edit button can open an editor in the page (JoineryTextEditor)
 * @version 1.0.1 - a file's bytes are fetched for the window alone
 * @version 1.0.0
 */
(function () {
	'use strict';

	// By extension: the type a picture's bytes are given here. The declared one
	// is often octet-stream, which no browser will draw.
	var IMAGE_TYPES = {
		png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', gif: 'image/gif',
		webp: 'image/webp', avif: 'image/avif', bmp: 'image/bmp'
	};

	// Columns and listings need alignment; prose is unreadable in a monospace column.
	var MONOSPACE = { text: 1, xlsx: 1, archive: 1, xml: 1 };

	var STATUS_NOTE = {
		empty: 'There are no words to read in this file: it is empty, or a scanned document. '
			+ 'Download it to look at it.',
		secured: 'This document is password-protected or restricted, so its text cannot be read.',
		failed: 'This file could not be read as text.',
		too_large: 'This file is too large to preview. Download it to read it.'
	};

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (text != null) e.textContent = text;
		return e;
	}

	function extension(name) { return String(name || '').toLowerCase().split('.').pop(); }

	function fmtBytes(n) {
		n = Number(n) || 0;
		if (n < 1024) return n + ' B';
		if (n < 1024 * 1024) return Math.round(n / 1024) + ' KB';
		return (n / (1024 * 1024)).toFixed(1) + ' MB';
	}

	/** An error whose message is for the person reading the window. */
	function told(message) {
		var e = new Error(message);
		e.told = true;
		return e;
	}

	function kindFor(type, name) {
		type = String(type || '').toLowerCase().split(';')[0].trim();
		var ext = extension(name);
		if (type === 'application/pdf' || ext === 'pdf') return window.JoineryPdfPages ? 'pdf' : null;
		for (var k in IMAGE_TYPES) { if (IMAGE_TYPES[k] === type) return 'image'; }
		if (IMAGE_TYPES[ext]) return 'image';
		return window.JoineryDocText ? JoineryDocText.kindFor(type, name) : null;
	}

	function button(label, press, primary) {
		var b = el('button', 'btn ' + (primary ? 'btn-primary' : 'btn-secondary'), label);
		b.type = 'button';
		b.addEventListener('click', press);
		return b;
	}

	function tool(icon, label, name) {
		var b = el('button', 'jy-fp-tool jy-fp-tool--' + icon);
		b.type = 'button';
		b.title = label;
		b.setAttribute('aria-label', label + ': ' + name);
		return b;
	}

	// ---- the window ----------------------------------------------------------

	function open(file) {
		var name = file.name || 'file';
		var isImage = file.kind === 'image';
		var isPdf = file.kind === 'pdf' && !!window.JoineryPdfPages;
		var closed = false, blobUrl = null, pdfDoc = null, pdfView = null, pdfTextNote = null;

		// The native dialog: it holds the focus, closes on Escape, and an unlock
		// prompt opened meanwhile (JoineryModal) stands above it.
		var dlg = el('dialog', 'jy-ui jy-fp');
		dlg.setAttribute('aria-label', 'Preview of ' + name);
		dlg.appendChild(el('h3', 'jy-fp-title', name));
		var note = el('p', 'jy-fp-note', isImage ? 'Loading the picture…' : (isPdf ? 'Opening the PDF…' : 'Reading…'));
		note.setAttribute('role', 'status');
		dlg.appendChild(note);

		var pages = el('div', 'jy-fp-pdf');
		var pre = el('pre', 'jy-fp-text');
		var img = el('img', 'jy-fp-image');
		img.alt = name;
		[pages, pre, img].forEach(function (box) { box.hidden = true; dlg.appendChild(box); });

		var actions = el('div', 'jy-fp-actions');
		// A PDF opens on its pages; this switches to its words and back.
		var toggle = button('Show text', function () { showPdfText(!pages.hidden); });
		toggle.disabled = true;
		var copy = button('Copy', function () {
			var write = navigator.clipboard && navigator.clipboard.writeText
				? navigator.clipboard.writeText(pre.textContent) : Promise.reject();
			write.then(function () {
				copy.textContent = 'Copied';
				setTimeout(function () { copy.textContent = 'Copy'; }, 1500);
			}).catch(function () { copy.textContent = 'Press Ctrl+C'; });
		});
		copy.disabled = true;
		if (isPdf) actions.appendChild(toggle);
		// Copy copies the words, so a picture has none rather than a dead one.
		if (!isImage) actions.appendChild(copy);
		if (file.edit && (file.edit.url || file.edit.press)) {
			actions.appendChild(button(file.edit.label || 'Edit', function () {
				if (!file.edit.press) { window.location.href = file.edit.url; return; }
				close();
				file.edit.press();
			}));
		}
		if (file.download) {
			actions.appendChild(button('Download', function () {
				if (typeof file.download === 'function') { file.download(); return; }
				var a = el('a');
				a.href = file.download;
				a.download = name;
				dlg.appendChild(a);
				a.click();
				a.remove();
			}));
		}
		actions.appendChild(button('Close', close, true));
		dlg.appendChild(actions);

		// Every way out ends here: what was read does not outlive the window.
		function close() {
			if (closed) return;
			closed = true;
			if (pdfView) { pdfView.destroy(); pdfView = null; }
			if (pdfDoc) { pdfDoc.destroy(); pdfDoc = null; }
			if (blobUrl) { URL.revokeObjectURL(blobUrl); blobUrl = null; }
			document.removeEventListener('joinery:vault-locked', close);
			if (dlg.open) dlg.close();
			dlg.remove();
			if (file.onClose) file.onClose();
		}
		dlg.addEventListener('close', close);
		dlg.addEventListener('click', function (e) { if (e.target === dlg) close(); });
		if (file.sealed) document.addEventListener('joinery:vault-locked', close);

		function say(text) { if (!closed) note.textContent = text; }
		function refuse(err, otherwise) {
			if (closed) return;
			note.textContent = (err && err.message && (err.told || !otherwise)) ? err.message : otherwise;
		}

		function showText() {
			Promise.resolve(file.text(say)).then(function (data) {
				if (closed) return;
				data = data || {};
				if (data.previewable === false) {
					say(data.reason || 'This kind of file cannot be shown as text.');
					return;
				}
				if (data.status !== 'ok') {
					say(STATUS_NOTE[data.status] || STATUS_NOTE.failed);
					return;
				}
				pre.textContent = data.text || '';
				pre.classList.toggle('jy-fp-mono', !!MONOSPACE[data.category]);
				pre.hidden = false;
				copy.disabled = false;
				say((data.category === 'archive' ? 'Contents' : 'Text only') + (file.onDevice ? ', read on this device' : '')
					+ '. Nothing in this file is opened or run. ' + fmtBytes(data.size_bytes)
					+ (data.truncated ? ', shown in part; the download has the rest.' : '.'));
			}).catch(function (err) { refuse(err); });
		}

		function showImage() {
			Promise.resolve(file.bytes(say)).then(function (bytes) {
				if (closed) return;
				var type = (bytes.type && bytes.type.indexOf('image/') === 0) ? bytes.type
					: (IMAGE_TYPES[extension(name)] || 'image/png');
				blobUrl = URL.createObjectURL(new Blob([bytes], { type: type }));
				img.onload = function () {
					img.hidden = false;
					say('The picture only, decoded as an image. Nothing else in the file is opened or run. '
						+ fmtBytes(file.size) + '.');
				};
				img.onerror = function () {
					say('This file is not a picture your browser can show. Download it if you want to open it yourself.');
				};
				img.src = blobUrl;
			}).catch(function (err) { refuse(err); });
		}

		function sayPages() {
			say((pdfDoc.count === 1 ? '1 page' : pdfDoc.count + ' pages') + ', drawn as pictures'
				+ (file.onDevice ? ' on this device' : '')
				+ '. Nothing in this file is run, and its links do not open. ' + fmtBytes(file.size) + '.');
		}

		async function showPdf() {
			try {
				var bytes = await file.bytes(say);
				if (bytes instanceof Blob) bytes = new Uint8Array(await bytes.arrayBuffer());
				if (closed) return;
				var doc = await JoineryPdfPages.open(bytes);
				if (closed) { doc.destroy(); return; }
				pdfDoc = doc;
				pages.hidden = false;
				var view = await doc.mount(pages);
				if (closed) return;
				pdfView = view;
				sayPages();
				toggle.disabled = false;
			} catch (err) {
				if (closed) return;
				pages.hidden = true;
				if (err && err.name === 'PasswordException') {
					say('This PDF is password-protected, so its pages cannot be shown.');
					return;
				}
				refuse(err, 'This file could not be opened as a PDF. Download it if you want to open it yourself.');
			}
		}

		function showPdfText(on) {
			pages.hidden = on;
			pre.hidden = !on || !pre.textContent;
			copy.disabled = !on || !pre.textContent;
			toggle.textContent = on ? 'Show pages' : 'Show text';
			if (!on) { sayPages(); if (pdfView) pdfView.redraw(); return; }
			if (pdfTextNote) { say(pdfTextNote); return; }
			say('Reading…');
			pdfDoc.text().then(function (got) {
				if (closed) return;
				if (!got.text) {
					pdfTextNote = 'There are no words to read in this PDF: it looks like a scanned document. Show pages to see it.';
				} else {
					pre.textContent = got.text;
					pre.hidden = !pages.hidden;
					pdfTextNote = 'Text only' + (file.onDevice ? ', read on this device' : '')
						+ '. Nothing in this file is run.'
						+ (got.truncated ? ' Shown in part; the download has the rest.' : '');
				}
				// Still on the words (pages hidden) when they arrive.
				if (pages.hidden) { say(pdfTextNote); copy.disabled = !pre.textContent; }
			}).catch(function () {
				pdfTextNote = 'The words in this PDF could not be read.';
				if (!closed && pages.hidden) say(pdfTextNote);
			});
		}

		document.body.appendChild(dlg);
		dlg.showModal();
		if (isImage) showImage(); else if (isPdf) showPdf(); else showText();
		return { close: close };
	}

	// ---- a file this site serves -----------------------------------------------

	/** A file's bytes by its address: an error the window can show when they do not come. */
	async function fetchBytes(url) {
		var res = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
		var type = res.headers.get('content-type') || '';
		if (res.status === 423) {
			var shut = told('Your vault is locked, so this file stays closed.');
			shut.locked = true;
			throw shut;
		}
		// Some download pages answer a refusal as a page and not as a failure.
		if (!res.ok || /text\/html/i.test(type)) throw told('This file could not be fetched.');
		return res.blob();
	}

	async function unlock(say, meanwhile) {
		say('Your vault is locked. Unlocking…');
		if (!window.JoineryVaultLock || !(await JoineryVaultLock.unlock())) {
			throw told('Your vault is locked, so this file stays closed.');
		}
		say(meanwhile);
	}

	function serverFile(d) {
		var edit = d.edit || null;
		// What a server-drawn page says the text editor opens (FilePreview::buttons()).
		if (edit && edit.text) {
			edit = { label: edit.label, press: function () { JoineryTextEditor.fromPage(d.edit.text); } };
		}
		return {
			name: d.name, size: d.size, kind: d.kind, sealed: !!d.sealed, edit: edit,
			download: d.download || d.url,
			bytes: async function (say) {
				try {
					return await fetchBytes(d.url);
				} catch (e) {
					if (!e.locked) throw e;
				}
				await unlock(say, 'Opening…');
				return fetchBytes(d.url);
			},
			text: async function (say) {
				var got = await joineryApi.post('file_text', { file_id: d.id });
				if (!got || !got.content_locked) return got;
				await unlock(say, 'Reading…');
				got = await joineryApi.post('file_text', { file_id: d.id });
				if (got && got.content_locked) throw told('Your vault is locked, so this file stays closed.');
				return got;
			}
		};
	}

	document.addEventListener('click', function (e) {
		var b = e.target.closest ? e.target.closest('[data-jy-preview]') : null;
		if (!b) return;
		e.preventDefault();
		open(serverFile(JSON.parse(b.getAttribute('data-jy-preview'))));
	});

	window.JoineryFilePreview = {
		open: open, serverFile: serverFile, kindFor: kindFor, fetchBytes: fetchBytes, told: told, tool: tool
	};
})();
