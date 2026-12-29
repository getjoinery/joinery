/**
 * Joinery Sign - the Check a document page (plugins/sign/views/check.php).
 *
 * The PDF is read here and never sent. For every signature in it, this finds
 * the byte range the signature covers and the signature's own data in the gap
 * between, hashes the covered bytes, and asks sign/document_check about the
 * hashes and the signature data.
 *
 * `whole` is what makes an answer "unchanged": the signature covers the file
 * from its first byte to its last, and the gap holds one hex string and
 * nothing else, so there is no byte in the file it does not account for.
 *
 * @version 1.0.0
 */
(function () {
	'use strict';

	var root = document.getElementById('sign-check');
	if (!root || !window.joineryApi) {
		return;
	}
	var MAX_SEALS = 8;
	var MAX_GAP = 65536;      // as PdfSeal::MAX_GAP: a larger one is not this site's
	var turn = 0;             // the file being checked; an answer about an earlier one is dropped

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text !== undefined) {
			node.textContent = text;
		}
		return node;
	}

	// ---- the page ----------------------------------------------------------

	var drop = el('label', 'jy-sign-check-drop');
	var input = el('input');
	input.type = 'file';
	input.accept = 'application/pdf,.pdf';
	drop.appendChild(el('strong', '', 'Choose a PDF'));
	drop.appendChild(el('span', 'jy-sign-check-quiet', 'or drop one here'));
	drop.appendChild(input);
	var answer = el('div');
	answer.setAttribute('role', 'status');
	root.appendChild(drop);
	root.appendChild(answer);

	input.addEventListener('change', function () {
		if (input.files[0]) {
			check(input.files[0]);
		}
		input.value = '';     // the same file can be chosen again
	});
	['dragenter', 'dragover'].forEach(function (name) {
		drop.addEventListener(name, function (event) { event.preventDefault(); drop.classList.add('is-over'); });
	});
	['dragleave', 'drop'].forEach(function (name) {
		drop.addEventListener(name, function (event) { event.preventDefault(); drop.classList.remove('is-over'); });
	});
	drop.addEventListener('drop', function (event) {
		if (event.dataTransfer && event.dataTransfer.files[0]) {
			check(event.dataTransfer.files[0]);
		}
	});

	function show(node) {
		while (answer.firstChild) {
			answer.removeChild(answer.firstChild);
		}
		answer.appendChild(node);
	}

	function card(name, data) {
		var box = el('div', 'jy-sign-check-answer is-' + data.result);
		box.appendChild(el('h2', '', data.title));
		box.appendChild(el('p', '', data.message));
		box.appendChild(el('p', 'jy-sign-check-quiet', name));
		if ((data.facts || []).length) {
			var list = el('dl');
			data.facts.forEach(function (fact) {
				list.appendChild(el('dt', '', fact.label));
				list.appendChild(el('dd', '', fact.value));
			});
			box.appendChild(list);
		}
		return box;
	}

	function check(file) {
		var mine = ++turn;
		show(el('p', 'jy-sign-check-quiet', 'Checking ' + file.name + '…'));
		read(file).then(function (body) {
			return window.joineryApi.post('sign/document_check', body);
		}).then(function (data) {
			if (mine === turn) {
				show(card(file.name, data));
			}
		}).catch(function (error) {
			if (mine === turn) {
				show(card(file.name, { result: 'problem', title: 'Not checked', message: (error && error.message) || 'This file could not be checked.' }));
			}
		});
	}

	// ---- the file ----------------------------------------------------------

	function hex(buffer) {
		return Array.prototype.map.call(new Uint8Array(buffer), function (b) { return (b < 16 ? '0' : '') + b.toString(16); }).join('');
	}

	function sha256(bytes) {
		return crypto.subtle.digest('SHA-256', bytes).then(hex);
	}

	function text(bytes, from, to) {
		return String.fromCharCode.apply(null, bytes.subarray(from, Math.min(to, bytes.length)));
	}

	function read(file) {
		if (!window.crypto || !crypto.subtle) {
			return Promise.reject(new Error('This browser cannot check a file. Open the page in an up-to-date browser.'));
		}
		return file.arrayBuffer().catch(function () {
			throw new Error('This file could not be read. It may be too large for this device.');
		}).then(function (buffer) {
			var bytes = new Uint8Array(buffer);
			if (text(bytes, 0, 1024).indexOf('%PDF-') === -1) {
				throw new Error('This is not a PDF.');
			}
			return Promise.all(signatures(bytes).map(function (one) {
				if (!one.cms) {
					return { cms: '', sha256: '', whole: false };
				}
				var covered = new Uint8Array(one.b + one.d);
				covered.set(bytes.subarray(one.a, one.a + one.b), 0);
				covered.set(bytes.subarray(one.c, one.c + one.d), one.b);
				return sha256(covered).then(function (sum) {
					return { cms: one.cms, sha256: sum, whole: one.whole };
				});
			})).then(function (seals) {
				return sha256(bytes).then(function (sum) {
					return { file_sha256: sum, seals: seals };
				});
			});
		});
	}

	/**
	 * Every signature in the file: the two stretches it covers (b bytes from
	 * a, d bytes from c) and its data, base64, or '' when that is not data
	 * this site's seal could have.
	 */
	function signatures(bytes) {
		var word = '/ByteRange';
		var found = [];
		for (var at = bytes.indexOf(0x2F); at !== -1 && found.length < MAX_SEALS; at = bytes.indexOf(0x2F, at + 1)) {
			if (bytes[at + 1] !== 0x42 || text(bytes, at, at + word.length) !== word) {
				continue;
			}
			var range = /^\s*\[\s*(\d{1,15})\s+(\d{1,15})\s+(\d{1,15})\s+(\d{1,15})\s*\]/.exec(text(bytes, at + word.length, at + word.length + 200));
			if (!range) {
				continue;
			}
			var a = +range[1], b = +range[2], c = +range[3], d = +range[4];
			var gap = a + b;
			if (gap + 2 > c || c + d > bytes.length || bytes[gap] !== 0x3C || bytes[c - 1] !== 0x3E) {
				continue;
			}
			var data = signatureData(bytes, gap + 1, c - 1);
			found.push({ a: a, b: b, c: c, d: d, cms: data ? data.cms : '', whole: !!data && data.clean && a === 0 && c + d === bytes.length });
		}
		return found;
	}

	/** The hex string from..to as one DER structure, and whether only zeros follow it. */
	function signatureData(bytes, from, to) {
		if (to - from > MAX_GAP || (to - from) % 2) {
			return null;
		}
		var digits = text(bytes, from, to);
		if (!/^30[0-9a-fA-F]*$/.test(digits)) {
			return null;
		}
		var length = parseInt(digits.substr(2, 2), 16);
		var head = 2;
		if (length > 0x80 && length < 0x84) {
			head = 2 + (length & 0x7F);
			length = parseInt(digits.substr(4, 2 * (head - 2)), 16);
		} else if (length >= 0x80) {
			return null;
		}
		var end = 2 * (head + length);
		if (!(end <= digits.length)) {
			return null;
		}
		var raw = '';
		for (var i = 0; i < end; i += 2) {
			raw += String.fromCharCode(parseInt(digits.substr(i, 2), 16));
		}
		return { cms: btoa(raw), clean: /^0*$/.test(digits.slice(end)) };
	}
})();
