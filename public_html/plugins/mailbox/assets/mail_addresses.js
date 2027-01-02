/**
 * MailAddresses - the address lines of a message, read in the browser as the
 * server reads them: the twin of MailAddressList.php.
 *
 *   MailAddresses.oneSender(line, decode)  The one address a From line names,
 *     {name, email}, or null when it does not name exactly one. decode turns a
 *     line's encoded words into text (MailboxMime gives it for a line as it
 *     arrived); a stored sender has none.
 *   MailAddresses.senderText(one)  What iem_sender holds for it.
 *   MailAddresses.storedSender(text)  A stored iem_sender or one entry of a
 *     stored list, read back: {name, email}, or null when it holds no address
 *     to show as one. (A machine without a domain, MAILER-DAEMON, is an email
 *     with no @.)
 *   MailAddresses.parse(header)  An address list's entries, [{name, email}].
 *
 * tests/fixtures/one_sender_cases.json is the list of From lines that this file
 * and MailAddressList must read alike (tests/one_sender_test.php).
 *
 * Vanilla JS, no DOM; runs under node too (module.exports). @version 1.0
 */
(function (root) {
	'use strict';

	// The longest text senderText() writes. iem_sender holds 500, so a longer stored text was cut to fit.
	var SENDER_BYTES = 496;
	var UNREADABLE = '(unreadable sender)';
	var MARKS = /[\u202A-\u202E\u2066-\u2069\u200E\u200F\u061C\u180E\u200B\u2060-\u2064\u206A-\u206F\uFEFF\u00AD\u{E0000}-\u{E007F}]/gu;
	// One side of an address: no space, no mark, nothing that belongs to a list, no sign that draws nothing.
	var ATOM = '[^\\p{Z}\\p{Cc}\\p{Cf}<>"@,;:()\\\\\\u034F\\u115F\\u1160\\u17B4\\u17B5\\u180B-\\u180F\\u2800\\u3164\\uFE00-\\uFE0F\\uFFA0\\u{1D159}\\u{E0100}-\\u{E01EF}]+';
	var ADDRESS = new RegExp('^(?!.*=\\?)(?:' + ATOM + '|"' + ATOM + '")@' + ATOM + '$', 'u');
	var FRONT = new RegExp('^"' + ATOM + '"$', 'u');
	var MACHINE = /^[A-Za-z0-9._+-]+$/;

	function bytes(s) { return new TextEncoder().encode(s); }

	/** s cut to at most max UTF-8 bytes, no character split. */
	function clip(s, max) {
		var b = bytes(s);
		if (b.length <= max) return s;
		var end = Math.max(0, max);
		while (end > 0 && (b[end] & 0xC0) === 0x80) end--;
		return new TextDecoder().decode(b.subarray(0, end));
	}

	/** The server's trim(): not the wider one of String.prototype.trim. */
	function trim(s) { return s.replace(/^[ \t\r\n\0\x0B]+|[ \t\r\n\0\x0B]+$/g, ''); }

	/**
	 * s with quoted strings and comments turned into spaces, same length; null when one never ends.
	 * What stands directly before an @ is part of an address: a quoted front ("ab..c"@x.example) stays,
	 * and one that holds more than an address may becomes quote marks, which no address holds.
	 */
	function blank(s) {
		var out = '', inQuote = false, depth = 0, start = 0;
		for (var i = 0; i < s.length; i++) {
			var c = s[i];
			if (!inQuote && depth === 0 && c !== '"' && c !== '(') { out += c; continue; }
			if (!inQuote && depth === 0) start = i;
			out += ' ';
			if (inQuote || depth > 0) {
				if (c === '\\' && i + 1 < s.length) { out += ' '; i++; }
				else if (inQuote) { inQuote = c !== '"'; }
				else if (c === '(') { depth++; }
				else if (c === ')') { depth--; }
				if (!inQuote && depth === 0 && s[i + 1] === '@') {
					var front = s.slice(start, i + 1);
					out = out.slice(0, start) + (FRONT.test(front) ? front : '"'.repeat(front.length));
				}
			} else if (c === '"') { inQuote = true; }
			else { depth = 1; }
		}
		return inQuote || depth > 0 ? null : out;
	}

	function splitTopLevel(s) {
		var pieces = [], buf = '', inQuote = false, depth = 0, inAngle = false;
		for (var i = 0; i < s.length; i++) {
			var c = s[i];
			if (inQuote) {
				if (c === '\\' && i + 1 < s.length) { buf += c + s[++i]; continue; }
				if (c === '"') inQuote = false;
				buf += c; continue;
			}
			if (depth > 0) {
				if (c === '\\' && i + 1 < s.length) { buf += c + s[++i]; continue; }
				if (c === '(') depth++; else if (c === ')') depth--;
				buf += c; continue;
			}
			if (c === '"') { inQuote = true; buf += c; }
			else if (c === '(') { depth = 1; buf += c; }
			else if (c === '<') { inAngle = true; buf += c; }
			else if (c === '>') { inAngle = false; buf += c; }
			else if (c === ':') { if (inAngle) buf += c; else buf = ''; }
			else if (c === ',' || c === ';') { if (inAngle) buf += c; else { pieces.push(buf); buf = ''; } }
			else buf += c;
		}
		pieces.push(buf);
		return pieces;
	}

	function stripComments(s) {
		var out = '', inQuote = false, depth = 0;
		for (var i = 0; i < s.length; i++) {
			var c = s[i];
			if (inQuote) {
				if (c === '\\' && i + 1 < s.length) { out += c + s[++i]; continue; }
				if (c === '"') inQuote = false;
				out += c; continue;
			}
			if (depth > 0) {
				if (c === '\\' && i + 1 < s.length) { i++; continue; }
				if (c === '(') depth++; else if (c === ')') depth--;
				continue;
			}
			if (c === '"') inQuote = true;
			else if (c === '(') { depth = 1; continue; }
			out += c;
		}
		return out;
	}

	/** Text somebody else chose: nothing in it forges an address, folds a line or turns the text around it. */
	function cleanName(name) {
		return trim(String(name).replace(MARKS, '').replace(/[\p{Cc}"<>\\]+/gu, ' ').replace(/\p{Z}+/gu, ' '));
	}

	function unquote(name) {
		name = trim(name);
		return name.length >= 2 && name[0] === '"' && name[name.length - 1] === '"'
			? name.slice(1, -1).replace(/\\([\s\S])/g, '$1') : name;
	}

	/** A name as it stands in a header line: unquoted, decoded, cleaned. */
	function nameOf(name, decode) {
		name = unquote(name);
		return cleanName((decode ? decode(name) : name).replace(/\0/g, ''));
	}

	function oneSender(line, decode) {
		line = String(line == null ? '' : line).replace(/\0/g, '');
		var visible = blank(line);
		if (visible === null) return null;
		var name = '', email;
		var brackets = Array.from(visible.matchAll(/<([^<>]*)>/g));
		if (brackets.length > 1) return null;
		if (brackets.length === 1) {
			var m = brackets[0];
			email = trim(m[1]);
			var rest = visible.slice(0, m.index) + ' ' + visible.slice(m.index + m[0].length);
			// An @ that stands alone or begins a word belongs to a name: "Smith, J @ Acme".
			if (/[<>]/.test(rest) || (/[,;]/.test(rest) && /[^ \t\r\n\f\v,;]@[^ \t\r\n\f\v,;]/.test(rest))) return null;
			name = line.slice(0, m.index);
		} else {
			email = trim(visible);
			var comment = /^[^()]*\(([\s\S]*)\)\s*$/.exec(line);
			if (comment) name = comment[1];
		}
		return isSender(email) ? { name: nameOf(name, decode), email: email } : null;
	}

	function isSender(email) {
		return bytes(email).length <= 320 && (ADDRESS.test(email) || MACHINE.test(email));
	}

	function text(name, email) {
		return name === '' || name.toLowerCase() === email.toLowerCase() ? email : '"' + name + '" <' + email + '>';
	}

	function senderText(one) {
		if (!one) return UNREADABLE;
		return text(trim(clip(cleanName(one.name), SENDER_BYTES - bytes(one.email).length - 5)), one.email);
	}

	/**
	 * Stricter than oneSender(), for a stored text may also be a decoded line, where a quote or a
	 * bracket out of somebody's name looks like one of the line's own. It is what senderText()
	 * writes, or a plain name before one bracket with no other address in front of it, or a bare
	 * address, with a comment behind it that holds no address either.
	 */
	function storedSender(stored) {
		stored = String(stored == null ? '' : stored);
		if (bytes(stored).length > SENDER_BYTES) return null;
		var name = '', email = trim(stored), m;
		if ((m = /^([^<>]*)<([^<>]*)>$/.exec(email))) {
			name = trim(m[1]);
			email = trim(m[2]);
			if (name.indexOf('@') !== -1 && !/^"[^"\\]*"$/.test(name)
					&& name.replace(/^[ "']+|[ "']+$/g, '').toLowerCase() !== email.toLowerCase()) return null;
		} else if ((m = /^([^()<>]*)\(([^"()<>@]*)\)$/.exec(email))) {
			name = m[2];
			email = trim(m[1]);
		}
		return isSender(email) ? { name: cleanName(unquote(name)), email: email } : null;
	}

	function parseEntry(piece) {
		var name = '', email = piece, m, last = null;
		var re = /<([^<>]*)>/g, visible = blank(piece);
		while ((m = re.exec(visible === null ? piece : visible)) !== null) last = m;
		if (last) {
			email = piece.slice(last.index + 1, last.index + last[0].length - 1);
			name = piece.slice(0, last.index);
		}
		email = trim(stripComments(email));
		if (!/^"[^"]+"@/.test(email)) email = email.replace(/^[ \t"']+|[ \t"']+$/g, '');
		if (email.indexOf('@') === -1 || email.replace(MARKS, '') !== email) return null;
		return { name: nameOf(stripComments(name)), email: email };
	}

	function parse(header) {
		var out = [], seen = {};
		splitTopLevel(String(header || '')).forEach(function (piece) {
			piece = piece.trim();
			if (!piece) return;
			var e = parseEntry(piece);
			if (!e) return;
			var key = e.email.toLowerCase();
			if (seen[key]) return;
			seen[key] = true;
			out.push(e);
		});
		return out;
	}

	var api = { oneSender: oneSender, senderText: senderText, storedSender: storedSender, parse: parse };
	if (typeof module !== 'undefined' && module.exports) module.exports = api;
	else root.MailAddresses = api;
})(typeof window !== 'undefined' ? window : globalThis);
