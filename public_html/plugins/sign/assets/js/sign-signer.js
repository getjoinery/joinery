/**
 * sign-signer.js - the signer's page: cover, consent, the document, adopt a
 * signature, finish, done.
 *
 * The page hands over the link's token and where the link stands (#sign-boot).
 * Every call is a sessionless API action carrying the token, and every answer
 * is the link's new state, which this script draws. Nothing is kept in the
 * browser: closing the page before "Finish and sign" loses only what was typed.
 *
 * A box is a button laid over its page. Pressing a text box opens a small
 * dialog with an ordinary input, so a phone never has to type into a box a
 * few millimetres high. Signature and initials are drawn, typed or uploaded
 * in a dialog and always leave it as one small PNG of one known shape
 * (600 x 200, or 300 x 200 for initials), so the server only ever receives
 * that.
 *
 * A signer with a passkey on this site (state.passkey) presses Finish once
 * and sees their device's passkey prompt: the page asks for the options
 * (sign/signer_passkey_options, the same body as Finish), hands them to
 * JoineryPasskeys.authenticate(), and sends Finish with the answer. It never
 * stands in their way: "Sign without my passkey" is beside Finish, and a
 * browser that cannot use passkeys signs without.
 *
 * An admin who is a draft's only signer gets the document step alone
 * (admin_sign_alone, boot.alone): their session is the credential, Finish is
 * sign/request_sign_alone, and the finished PDF downloads at once. Confirming
 * with their own passkey goes the same way as a signer's, through
 * sign/request_passkey_options.
 *
 * @version 1.4.0 - Sign without my passkey
 * @version 1.3.0 - an only signer's passkey; the date and time box
 * @version 1.2.0 - boot.alone
 */
(function () {
	'use strict';

	var root = document.getElementById('sign-app');
	var bootEl = document.getElementById('sign-boot');
	if (!root || !bootEl || !window.joineryApi) {
		return;
	}
	var api = window.joineryApi;
	var boot = JSON.parse(bootEl.textContent);
	var alone = boot.alone || null;
	// What every call carries to say who is asking.
	var credential = alone ? { request_id: alone.request_id, layout: alone.layout } : { token: boot.token };
	var state = boot.state;

	var INK = '#0b1f5c';
	var SCRIPT_FONT = '"Snell Roundhand", "Apple Chancery", "Segoe Script", "Lucida Handwriting", "Brush Script MT", "Bradley Hand", cursive';

	// What the signer has entered on the document step.
	var values = {};          // box id -> text ('1' for a ticked checkbox)
	var adopted = { signature: null, initials: null };   // base64 PNG
	var how = 'drawn';
	var placed = {};          // box id -> true once a signature or initials box has been pressed
	var view = null;
	var doc = null;
	var boxEls = {};

	// ---- helpers -----------------------------------------------------------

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

	var notice = el('p', { class: 'jy-sign-notice', role: 'alert' });

	function say(text) {
		notice.textContent = text || '';
		if (text) {
			notice.scrollIntoView({ block: 'nearest' });
		}
	}

	/** Call a signer action and draw the state it answers. */
	function call(action, body, button) {
		if (button) {
			button.disabled = true;
		}
		say('');
		return api.post('sign/' + action, Object.assign({}, credential, body || {})).then(function (data) {
			if (button) {
				button.disabled = false;
			}
			if (data.state) {
				state = data.state;
			}
			return data;
		}).catch(function (error) {
			if (button) {
				button.disabled = false;
			}
			say((error && error.message) || 'That did not work. Check your connection and try again.');
			throw error;
		});
	}

	function card(children) {
		return el('div', { class: 'jy-sign-card' }, children);
	}

	function openDialog(title) {
		var dialog = el('dialog', { class: 'jy-ui jy-sign-dialog', 'aria-label': title });
		var body = el('div', { class: 'jy-sign-dialog-body' });
		var foot = el('div', { class: 'jy-sign-dialog-foot' });
		dialog.appendChild(el('h2', { text: title }));
		dialog.appendChild(body);
		dialog.appendChild(foot);
		document.body.appendChild(dialog);
		dialog.addEventListener('close', function () {
			if (dialog.parentNode) {
				dialog.parentNode.removeChild(dialog);
			}
		});
		dialog.showModal();
		return { dialog: dialog, body: body, foot: foot, close: function () { dialog.close(); } };
	}

	// ---- the steps ---------------------------------------------------------

	function render() {
		if (view) {
			view.destroy();
			view = null;
		}
		if (doc) {
			doc.destroy();
			doc = null;
		}
		clear(root);
		root.classList.toggle('is-document', state.step === 'document');
		var steps = {
			cover: renderCover, consent: renderConsent, document: renderDocument, downloaded: renderDownloaded
		};
		(steps[state.step] || renderStatus)();
		root.appendChild(notice);
		say('');
	}

	function renderCover() {
		var go = el('button', { type: 'button', class: 'btn btn-primary btn-lg', text: 'Review document' });
		go.addEventListener('click', function () { call('signer_open', {}, go).then(render, function () {}); });
		root.appendChild(card([
			el('h1', { text: state.title }),
			el('p', { text: state.sender + ' sent you this document to sign, ' + state.name + '.' }),
			el('p', { class: 'jy-sign-muted', text: 'It can be signed until ' + state.expires + '. You will read the document before you sign anything.' }),
			go
		]));
	}

	function renderConsent() {
		var tick = el('input', { type: 'checkbox', class: 'form-check-input', id: 'sign-agree' });
		var go = el('button', { type: 'button', class: 'btn btn-primary btn-lg', text: 'Continue', disabled: true });
		tick.addEventListener('change', function () { go.disabled = !tick.checked; });
		go.addEventListener('click', function () { call('signer_consent', { agree: 1 }, go).then(render, function () {}); });
		root.appendChild(card([
			el('h1', { text: 'Before you read the document' }),
			el('div', { class: 'jy-sign-disclosure', text: state.disclosure }),
			el('label', { class: 'form-check', for: 'sign-agree' }, [tick,
				el('span', { class: 'form-check-label', text: 'I agree to use electronic records and signatures' })]),
			el('div', { class: 'jy-sign-row' }, [go,
				el('button', { type: 'button', class: 'btn btn-ghost', text: 'Decline', on: { click: askDecline } })])
		]));
	}

	function renderStatus() {
		var words = {
			waiting: ['It is not your turn yet', 'Others sign this document before you. You will get an email when it is your turn.'],
			signed: ['You have signed', 'You will get the finished document by email when everyone has signed.'],
			finishing: ['Everyone has signed', 'The finished document is being prepared and is on its way to you by email.'],
			completed: ['This document is complete', 'Everyone has signed. The finished document was sent to you by email.'],
			declined: ['This document was declined', 'A signer declined to sign, so signing has stopped for everyone.'],
			voided: ['This request was cancelled', 'The sender cancelled it. There is nothing more for you to do.'],
			expired: ['This request has expired', 'It was not signed by everyone in time. Ask the sender to send it again.'],
			revoked: ['This link no longer works', 'Open the link in the most recent email you were sent.'],
			invalid: ['This link is not valid', 'Open the link in the most recent email you were sent.'],
			off: ['Signing is not available', 'This site has signing switched off. Ask the sender.']
		}[state.step] || ['This link is not valid', ''];
		var parts = [el('h1', { text: words[0] })];
		if (state.title) {
			parts.push(el('p', { class: 'jy-sign-muted', text: state.title }));
		}
		parts.push(el('p', { text: words[1] }));
		if (state.step === 'completed') {
			if (state.can_download) {
				var get = el('button', { type: 'button', class: 'btn btn-primary', text: 'Download the finished document' });
				get.addEventListener('click', function () { download(get); });
				parts.push(get);
			} else {
				parts.push(el('p', { class: 'jy-sign-muted', text: 'This link no longer downloads the document. Ask the sender for a copy.' }));
			}
		}
		root.appendChild(card(parts));
	}

	function download(button) {
		call('signer_download', {}, button).then(function (data) {
			return saveFile(data.download);
		}).catch(function (error) {
			say((error && error.message) || 'The document could not be downloaded.');
		});
	}

	/**
	 * Fetched and handed over under the document's own name: the stored file
	 * is named for what it is, not for its title.
	 */
	function saveFile(file) {
		return fetch(file.url, { credentials: 'same-origin' }).then(function (response) {
			if (!response.ok) {
				throw new Error('The document could not be downloaded (' + response.status + ').');
			}
			return response.blob();
		}).then(function (blob) {
			var url = URL.createObjectURL(blob);
			var link = el('a', { href: url, download: file.name });
			document.body.appendChild(link);
			link.click();
			document.body.removeChild(link);
			setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
		});
	}

	/** The only signer has signed: the finished PDF downloads by itself, and again on a press. */
	function renderDownloaded() {
		function get() {
			say('');
			saveFile(state.download).catch(function (error) {
				say((error && error.message) || 'The document could not be downloaded.');
			});
		}
		root.appendChild(card([
			el('h1', { text: 'Signed' }),
			el('p', { class: 'jy-sign-muted', text: state.title }),
			el('p', { text: 'Your signed document is downloading. If it does not start, use the button.' }),
			el('div', { class: 'jy-sign-row' }, [
				el('button', { type: 'button', class: 'btn btn-primary', text: 'Download', on: { click: get } }),
				el('a', { class: 'btn btn-secondary', href: state.view_url, text: 'View the record' }),
				el('a', { class: 'btn btn-ghost', href: alone.list_url, text: 'All signatures' })
			])
		]));
		get();
	}

	function askDecline() {
		var d = openDialog('Decline to sign');
		var reason = el('textarea', { class: 'form-control', rows: 4, maxlength: 1000, 'aria-label': 'Reason' });
		d.body.appendChild(el('p', { text: 'Signing stops for everyone, and the sender is told. You can say why:' }));
		d.body.appendChild(reason);
		var go = el('button', { type: 'button', class: 'btn btn-danger', text: 'Decline' });
		go.addEventListener('click', function () {
			call('signer_decline', { reason: reason.value }, go).then(function () { d.close(); render(); }, function () { d.close(); });
		});
		d.foot.appendChild(el('button', { type: 'button', class: 'btn btn-ghost', text: 'Go back', on: { click: d.close } }));
		d.foot.appendChild(go);
		reason.focus();
	}

	// ---- the document ------------------------------------------------------

	var progressEl, finishBtn, skipBtn, nextBtn;

	function isImage(f) {
		return f.kind === 'signature' || f.kind === 'initials';
	}

	/** The site fills these in, whatever the page sends. */
	function isDated(f) {
		return f.kind === 'date' || f.kind === 'datetime';
	}

	function filled(f) {
		if (isDated(f)) {
			return true;
		}
		if (isImage(f)) {
			return !!placed[f.id] && !!adopted[f.kind];
		}
		return (values[f.id] || '') !== '';
	}

	function mustFill(f) {
		return f.required && !filled(f);
	}

	function renderDocument() {
		values = {};
		placed = {};
		boxEls = {};
		state.fields.forEach(function (f) { values[f.id] = f.value || ''; });

		progressEl = el('span', { class: 'jy-sign-progress', role: 'status' });
		nextBtn = el('button', { type: 'button', class: 'btn btn-secondary', text: 'Next', on: { click: goNext } });
		finishBtn = el('button', { type: 'button', class: 'btn btn-primary', text: finishWords(), on: { click: function () { finish(false); } } });
		skipBtn = state.passkey && !alone && el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: 'Sign without my passkey', on: { click: function () { finish(true); } } });
		var bar = el('div', { class: 'jy-sign-bar' }, [
			el('strong', { class: 'jy-sign-bar-title', text: state.title }),
			progressEl, nextBtn, finishBtn, skipBtn,
			alone ? el('a', { class: 'btn btn-ghost btn-sm', href: alone.edit_url, text: 'Back to editing' })
				: el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: 'Decline', on: { click: askDecline } }),
			alone && el('p', { class: 'jy-sign-muted jy-sign-agreement', text: alone.agreement })
		]);
		var pages = el('div', { class: 'jy-sign-pages' });
		var loading = el('p', { class: 'jy-sign-muted', text: 'Loading the document…' });
		pages.appendChild(loading);
		root.appendChild(bar);
		if (alone) {
			root.appendChild(el('p', { class: 'jy-sign-muted jy-sign-aside', text: alone.not_for }));
		}
		root.appendChild(pages);
		updateProgress();

		window.JoineryPdfPages.open(state.file_url).then(function (opened) {
			doc = opened;
			pages.removeChild(loading);
			return doc.mount(pages, {
				sizes: state.pages,
				onPage: function (box, number) {
					var size = state.pages[number - 1];
					state.others.filter(function (o) { return o.page === number; }).forEach(function (o) { box.appendChild(otherBox(o, size)); });
					state.fields.filter(function (f) { return f.page === number; }).forEach(function (f) {
						var node = myBox(f, size);
						boxEls[f.id] = node;
						box.appendChild(node);
					});
				}
			});
		}).then(function (mounted) {
			view = mounted;
			scalePages(pages);
			var timer = null;
			window.addEventListener('resize', function () {
				clearTimeout(timer);
				timer = setTimeout(function () {
					scalePages(pages);
					if (view) {
						view.redraw();
					}
				}, 200);
			});
		}).catch(function (error) {
			loading.textContent = 'The document could not be shown: ' + ((error && error.message) || 'unknown error') + '. Reload the page.';
		});
	}

	/** Text on a page is sized in points; tell each page how many pixels a point is right now. */
	function scalePages(pages) {
		Array.prototype.forEach.call(pages.querySelectorAll('.jy-pdf-page'), function (box) {
			var size = state.pages[Number(box.getAttribute('data-page')) - 1];
			box.style.setProperty('--pt', (box.clientWidth / size.width) + 'px');
		});
	}

	function position(node, f, size) {
		node.style.left = (f.x / size.width * 100) + '%';
		node.style.top = (f.y / size.height * 100) + '%';
		node.style.width = (f.w / size.width * 100) + '%';
		node.style.height = (f.h / size.height * 100) + '%';
		node.style.fontSize = 'calc(var(--pt, 1px) * ' + (f.size || 10) + ')';
	}

	function otherBox(o, size) {
		var node = el('div', { class: 'jy-sign-other' });
		position(node, o, size);
		if (o.image) {
			node.appendChild(el('img', { src: state.images[o.image], alt: 'Another signer\'s ' + o.kind }));
		} else {
			node.textContent = o.kind === 'checkbox' ? '✓' : o.value;
		}
		return node;
	}

	function myBox(f, size) {
		var node = el('button', { type: 'button', class: 'jy-sign-mine jy-sign-mine--' + f.kind, 'data-id': f.id });
		position(node, f, size);
		node.addEventListener('click', function () { pressBox(f); });
		paintMine(node, f);
		return node;
	}

	function paintMine(node, f) {
		clear(node);
		var label = { signature: 'Sign here', initials: 'Initial', date: '', name: 'Your name', text: f.label || 'Type here', checkbox: '' }[f.kind];
		var done = filled(f);
		node.classList.toggle('is-filled', done);
		node.classList.toggle('is-required', !!f.required);
		if (isImage(f) && done) {
			node.appendChild(el('img', { src: 'data:image/png;base64,' + adopted[f.kind], alt: 'Your ' + f.kind }));
			node.setAttribute('aria-label', 'Your ' + f.kind + ', placed. Press to change it.');
		} else if (f.kind === 'checkbox') {
			node.textContent = done ? '✓' : '';
			node.setAttribute('aria-label', (done ? 'Ticked' : 'Not ticked') + ' checkbox' + (f.required ? ', required' : ''));
			node.setAttribute('aria-pressed', done ? 'true' : 'false');
		} else if (f.kind === 'datetime') {
			// The time printed is when Finish is pressed, so none is shown before.
			node.appendChild(el('span', { class: 'jy-sign-mine-hint', text: 'Set when you finish' }));
			node.setAttribute('aria-label', 'Date and time signed: set when you finish');
		} else if (done) {
			node.textContent = values[f.id];
			node.setAttribute('aria-label', f.kind + ': ' + values[f.id]);
		} else {
			node.appendChild(el('span', { class: 'jy-sign-mine-hint', text: label }));
			node.setAttribute('aria-label', label + (f.required ? ', required' : ', optional'));
		}
	}

	function repaint() {
		state.fields.forEach(function (f) {
			if (boxEls[f.id]) {
				paintMine(boxEls[f.id], f);
			}
		});
		updateProgress();
	}

	function updateProgress() {
		var required = state.fields.filter(function (f) { return f.required; });
		var left = required.filter(mustFill).length;
		progressEl.textContent = left === 0 ? 'Ready to finish' : left + (left === 1 ? ' box' : ' boxes') + ' left';
		nextBtn.hidden = left === 0;
		finishBtn.classList.toggle('btn-primary', left === 0);
		finishBtn.classList.toggle('btn-outline', left !== 0);
	}

	function goNext() {
		var next = state.fields.filter(mustFill)[0];
		if (!next || !boxEls[next.id]) {
			return;
		}
		boxEls[next.id].scrollIntoView({ block: 'center', behavior: 'smooth' });
		boxEls[next.id].focus({ preventScroll: true });
		boxEls[next.id].classList.add('is-pointed');
		setTimeout(function () { boxEls[next.id].classList.remove('is-pointed'); }, 1600);
	}

	function pressBox(f) {
		if (isDated(f)) {
			return;
		}
		if (f.kind === 'checkbox') {
			values[f.id] = values[f.id] ? '' : '1';
			repaint();
			return;
		}
		if (isImage(f)) {
			if (adopted[f.kind] && !placed[f.id]) {
				placed[f.id] = true;      // already adopted: one press places it
				repaint();
				return;
			}
			adopt(f.kind, function () {
				placed[f.id] = true;
				repaint();
			});
			return;
		}
		var d = openDialog(f.kind === 'name' ? 'Your name' : (f.label || 'Type here'));
		var input = el('input', { type: 'text', class: 'form-control', maxlength: f.max, 'aria-label': f.label || 'Text' });
		input.value = values[f.id] || '';
		d.body.appendChild(input);
		d.body.appendChild(el('p', { class: 'jy-sign-muted', text: 'Up to ' + f.max + ' characters fit in this box.' }));
		function done() {
			values[f.id] = input.value.trim();
			d.close();
			repaint();
		}
		input.addEventListener('keydown', function (event) {
			if (event.key === 'Enter') {
				event.preventDefault();
				done();
			}
		});
		d.foot.appendChild(el('button', { type: 'button', class: 'btn btn-ghost', text: 'Cancel', on: { click: d.close } }));
		d.foot.appendChild(el('button', { type: 'button', class: 'btn btn-primary', text: 'Done', on: { click: done } }));
		input.focus();
	}

	// ---- adopt a signature -------------------------------------------------

	function adopt(kind, onDone) {
		var size = state.sizes[kind];
		var d = openDialog(kind === 'signature' ? 'Your signature' : 'Your initials');
		var canvas = el('canvas', { class: 'jy-sign-pad', width: size[0], height: size[1], 'aria-label': 'Draw here' });
		canvas.style.aspectRatio = size[0] + ' / ' + size[1];
		var ctx = canvas.getContext('2d');
		var mode = 'draw';
		var hasInk = false;
		var typed = el('input', { type: 'text', class: 'form-control', maxlength: 60, 'aria-label': 'Type your ' + (kind === 'signature' ? 'name' : 'initials') });
		typed.value = kind === 'signature' ? state.name : state.name.split(/\s+/).map(function (part) { return part.charAt(0); }).join('').toUpperCase().slice(0, 4);
		var file = el('input', { type: 'file', accept: 'image/png,image/jpeg', class: 'form-control', 'aria-label': 'Choose a picture of your ' + kind });
		var hint = el('p', { class: 'jy-sign-muted' });
		var problem = el('p', { class: 'jy-sign-notice', role: 'alert' });

		function wipe() {
			ctx.clearRect(0, 0, canvas.width, canvas.height);
			hasInk = false;
		}

		function drawTyped() {
			wipe();
			var text = typed.value.trim();
			if (!text) {
				return;
			}
			var px = Math.round(canvas.height * 0.55);
			ctx.fillStyle = INK;
			ctx.textBaseline = 'middle';
			ctx.textAlign = 'center';
			do {
				ctx.font = 'italic ' + px + 'px ' + SCRIPT_FONT;
				px -= 4;
			} while (ctx.measureText(text).width > canvas.width - 40 && px > 16);
			ctx.fillText(text, canvas.width / 2, canvas.height / 2);
			hasInk = true;
		}

		/** A photo of a signature becomes ink on nothing: dark pixels kept, paper made clear. */
		function drawUpload(image) {
			wipe();
			var scale = Math.min(canvas.width / image.width, canvas.height / image.height);
			var w = image.width * scale;
			var h = image.height * scale;
			ctx.drawImage(image, (canvas.width - w) / 2, (canvas.height - h) / 2, w, h);
			var data = ctx.getImageData(0, 0, canvas.width, canvas.height);
			var px = data.data;
			for (var i = 0; i < px.length; i += 4) {
				var light = 0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2];
				var alpha = px[i + 3] === 0 ? 0 : Math.max(0, Math.min(255, (190 - light) * 3));
				px[i] = 11;
				px[i + 1] = 31;
				px[i + 2] = 92;
				px[i + 3] = alpha;
				if (alpha > 60) {
					hasInk = true;
				}
			}
			ctx.putImageData(data, 0, 0);
		}

		var last = null;
		function point(event) {
			var rect = canvas.getBoundingClientRect();
			return { x: (event.clientX - rect.left) / rect.width * canvas.width, y: (event.clientY - rect.top) / rect.height * canvas.height };
		}
		canvas.addEventListener('pointerdown', function (event) {
			if (mode !== 'draw') {
				return;
			}
			event.preventDefault();
			canvas.setPointerCapture(event.pointerId);
			last = point(event);
			ctx.fillStyle = INK;
			ctx.beginPath();
			ctx.arc(last.x, last.y, 2.2, 0, Math.PI * 2);
			ctx.fill();
			hasInk = true;
		});
		canvas.addEventListener('pointermove', function (event) {
			if (mode !== 'draw' || !last) {
				return;
			}
			var now = point(event);
			ctx.strokeStyle = INK;
			ctx.lineWidth = 4.4;
			ctx.lineCap = 'round';
			ctx.lineJoin = 'round';
			ctx.beginPath();
			ctx.moveTo(last.x, last.y);
			ctx.lineTo(now.x, now.y);
			ctx.stroke();
			last = now;
		});
		['pointerup', 'pointercancel', 'pointerleave'].forEach(function (name) {
			canvas.addEventListener(name, function () { last = null; });
		});

		var tabs = el('div', { class: 'jy-sign-tabs', role: 'tablist' });
		var modes = [['draw', 'Draw'], ['type', 'Type'], ['upload', 'Upload a picture']];
		function setMode(next) {
			mode = next;
			wipe();
			problem.textContent = '';
			Array.prototype.forEach.call(tabs.children, function (tab) {
				tab.setAttribute('aria-selected', tab.getAttribute('data-mode') === mode ? 'true' : 'false');
				tab.classList.toggle('btn-primary', tab.getAttribute('data-mode') === mode);
				tab.classList.toggle('btn-secondary', tab.getAttribute('data-mode') !== mode);
			});
			typed.hidden = mode !== 'type';
			file.hidden = mode !== 'upload';
			canvas.classList.toggle('is-drawing', mode === 'draw');
			hint.textContent = { draw: 'Draw with your finger, a pen or the mouse.', type: 'Your name is set in a handwriting-style font.', upload: 'A photo of your signature on white paper works best.' }[mode];
			if (mode === 'type') {
				drawTyped();
				typed.focus();
			}
		}
		modes.forEach(function (m) {
			tabs.appendChild(el('button', { type: 'button', class: 'btn btn-sm btn-secondary', role: 'tab', 'data-mode': m[0], text: m[1], on: { click: function () { setMode(m[0]); } } }));
		});
		typed.addEventListener('input', drawTyped);
		file.addEventListener('change', function () {
			var chosen = file.files && file.files[0];
			if (!chosen) {
				return;
			}
			var url = URL.createObjectURL(chosen);
			var image = new Image();
			image.onload = function () { drawUpload(image); URL.revokeObjectURL(url); };
			image.onerror = function () { problem.textContent = 'That picture could not be read.'; URL.revokeObjectURL(url); };
			image.src = url;
		});

		d.body.appendChild(tabs);
		d.body.appendChild(typed);
		d.body.appendChild(file);
		d.body.appendChild(canvas);
		d.body.appendChild(hint);
		d.body.appendChild(problem);
		d.foot.appendChild(el('button', { type: 'button', class: 'btn btn-ghost', text: 'Clear', on: { click: function () { wipe(); if (mode === 'type') { typed.value = ''; } } } }));
		d.foot.appendChild(el('button', { type: 'button', class: 'btn btn-ghost', text: 'Cancel', on: { click: d.close } }));
		d.foot.appendChild(el('button', {
			type: 'button', class: 'btn btn-primary', text: kind === 'signature' ? 'Use this signature' : 'Use these initials',
			on: {
				click: function () {
					if (!hasInk) {
						problem.textContent = mode === 'draw' ? 'Draw your ' + kind + ' first.' : (mode === 'type' ? 'Type it first.' : 'Choose a picture first.');
						return;
					}
					var base64 = canvas.toDataURL('image/png').split(',')[1];
					if (Math.ceil(base64.length * 3 / 4) > state.max_image_bytes) {
						problem.textContent = 'That is too detailed to use. Try drawing or typing it instead.';
						return;
					}
					adopted[kind] = base64;
					if (kind === 'signature') {
						how = { draw: 'drawn', type: 'typed', upload: 'uploaded' }[mode];
					}
					d.close();
					onDone();
				}
			}
		}));
		setMode('draw');
	}

	// ---- finish ------------------------------------------------------------

	/** @param {boolean} skip sign without the passkey they were offered */
	function finish(skip) {
		var missing = state.fields.filter(mustFill);
		if (missing.length) {
			say(missing.length === 1 ? 'One box still needs you.' : missing.length + ' boxes still need you.');
			goNext();
			return;
		}
		var sent = {};
		state.fields.forEach(function (f) {
			if (!isImage(f) && !isDated(f)) {
				sent[f.id] = values[f.id] || '';
			}
		});
		var body = { values: sent, how: how };
		if (adopted.signature) {
			body.signature_png = adopted.signature;
		}
		if (adopted.initials) {
			body.initials_png = adopted.initials;
		}
		var sign = alone ? 'request_sign_alone' : 'signer_finish';
		var supported = !!window.JoineryPasskeys && window.JoineryPasskeys.isSupported();
		if (state.passkey && alone && !supported) {
			say('This browser cannot use passkeys. Use an up-to-date browser on the device that holds your passkey, or go back to editing and untick Confirm with my passkey.');
			return;
		}
		finishBtn.textContent = 'Signing…';
		if (skipBtn) {
			skipBtn.disabled = true;
		}
		if (!state.passkey || skip || !supported) {
			if (!alone) {
				body.skip_passkey = 1;      // said even when none was offered here, so a passkey made usable since cannot stop them
			}
			call(sign, body, finishBtn).then(signed, ready);
			return;
		}
		// The passkey signs a statement of exactly this body; Finish sends it again with the answer.
		call(alone ? 'request_passkey_options' : 'signer_passkey_options', body, finishBtn).then(function (data) {
			finishBtn.disabled = true;
			finishBtn.textContent = 'Waiting for your passkey…';
			return window.JoineryPasskeys.authenticate(data.passkey_options).then(function (assertion) {
				finishBtn.textContent = 'Signing…';
				return call(sign, Object.assign({ passkey: JSON.stringify(assertion) }, body), finishBtn).then(signed);
			}, function () {
				finishBtn.disabled = false;
				say('Your passkey did not confirm, so nothing was signed. Everything you filled in is still here. Press the button to try again' + (alone ? '.' : ', or sign without it.'));
				throw new Error('cancelled');
			});
		}).catch(ready);
	}

	/** The buttons as they stood before Finish was pressed. */
	function ready() {
		finishBtn.textContent = finishWords();
		if (skipBtn) {
			skipBtn.disabled = false;
		}
	}

	/** Finish went through: draw what comes next. */
	function signed(data) {
		if (alone) {
			if (!data.download) {
				window.location.href = data.view_url;     // signed; that page says why the PDF is not made yet
				return;
			}
			state = { step: 'downloaded', title: state.title, download: data.download, view_url: data.view_url };
		}
		render();
	}

	function finishWords() {
		return state.passkey ? 'Finish and sign with your passkey' : 'Finish and sign';
	}

	render();
})();
