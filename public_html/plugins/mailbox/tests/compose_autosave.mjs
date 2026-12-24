/**
 * Saving a draft while it is written: the words are saved whatever happens to
 * its files, a file the server refuses costs neither them nor the other files,
 * and a save that kept less than the compose holds is shown at once (B434).
 * Leaving the compose while a save runs still saves its last words, each file
 * once (B482), and a draft discarded during its first save does not come back
 * (B483); for a plain draft and for one sealed here (Fortress). A send belongs
 * to the compose it was pressed in: that message goes, whole, whatever is opened
 * after, and nothing else does (B497); its end touches no other compose (B498).
 * A draft being opened takes no compose, conversation or other draft over that
 * was opened while it loaded (B517); nor does a conversation that loads late, and
 * a message begun meanwhile stays open beside it (B527). A file that is up late
 * puts no older words back (B549), and a page left while its message is on its
 * way keeps that message as a draft only when it does go (B547). A link that names
 * an address opens a new message to it (?compose=ADDRESS).
 *
 * The draft functions are sliced out of mailbox_reader.js by their markers and
 * run over a small stand-in for the page and the server; a slice that no longer
 * resolves is a failure (see sender_name.mjs).
 *
 * @version 1.10 - an end-to-end draft's files go with it when it is sent or deleted elsewhere
 * @version 1.9 - the line that says a message goes directly
 * @version 1.8 - a send whose draft was sent or deleted elsewhere
 * @version 1.7 - a new message to the address a link named
 * @version 1.6 - the page going away: during a file's upload, and during a send
 * @version 1.5 - where a reply opens, and the reply buttons beside an open compose (B578)
 * @version 1.4 - opening a conversation: what else was opened while it loaded
 * @version 1.3 - opening a draft: what else was opened while it loaded
 * @version 1.2 - sending: what goes when the compose is left, and what the end of a send may close
 * @version 1.1 - leaving and discarding while a save runs, Fortress drafts
 * @version 1.0
 */

import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(join(here, '..', 'assets', 'mailbox_reader.js'), 'utf8');

function slice(start, end) {
	const from = source.indexOf(start);
	const to = source.indexOf(end, from);
	if (from < 0 || to < 0) {
		console.log('  FAIL: could not find ' + start + ' in mailbox_reader.js (markers moved)');
		console.log('RESULT: FAIL 0 1');
		process.exit(1);
	}
	return source.slice(from, to);
}

const code = slice('var pendingFiles = [];', 'function renderAttachStrip(')
	+ slice('var refusedFiles = [];', '// The files the strip says were not attached')
	+ slice('var inlineImages = [];', 'function updateRichPlaceholder(')
	+ slice('function insertInlineImage(', 'function onRichPaste(')
	+ slice('function openCompose(mode', '// Fill the From select')
	+ slice('function openComposeNew(', '// ---- drafts (autosave')
	+ slice('// ---- drafts (autosave', '// ---- end-to-end (Fortress) compose')
	+ slice('function composeIsFortress(', 'function aliasIsFortress(')
	+ slice('function leaveDraft()', '// A From change across custody')
	+ slice('function submitCompose(e)', '// Showing a conversation marks it read')
	+ slice('function parkCompose()', '// The compose error on screen')
	+ slice('var saveOnGoing = function', '// Rich-text toolbar')
	+ slice('// Open a saved draft from the Drafts list', '// Close the compose panel.')
	+ slice('// Close the compose panel.', '// True when there is no open compose panel')
	+ slice('function showComposeError(', '// The "Replying to Ann')
	+ 'function hideComposeError()' + slice('function hideComposeError()', '// Send-capability preflight').slice('function hideComposeError()'.length);

/** A compose on a page of its own, over a server that keeps its drafts. */
function compose(level = 'standard') {
	const fields = { mbx_mode: 'new', mbx_source_id: '', mbx_to: 'ann@x.example', mbx_cc: '', mbx_bcc: '', mbx_subject: 'Letter' };
	const page = { asked: [], says: true, html: 'words', error: null, alerts: [], timers: [], closed: false, api: [], level, repaints: 0, threadsClosed: 0,
		send: { tagName: 'BUTTON', disabled: false, textContent: 'Send' }, unlocks: true, on: {} };
	// The page goes: is the writer asked first, and what does it do once it goes?
	page.leave = () => { let asked = false; page.on.beforeunload({ preventDefault() { asked = true; } }); return asked; };
	// hold: a save waits for it before the server does anything; stored: every file the server was given;
	// sent: every message that went; sendHold and sendAnswer: the same as hold and answer, for a send
	// reads: per draft id, what its reading waits for, or fails with
	const server = { reads: {}, drafts: {}, saves: 0, made: 0, answer: null, hold: null, stored: [], sent: [], sendHold: null, sendAnswer: null };
	const newId = () => String(100 + server.made++);
	const panel = { get hidden() { return page.closed; }, set hidden(h) { page.closed = h; }, scrollIntoView() {} };
	const el = id => id === 'mbx_body_rich' ? { focus() {}, querySelector: () => null }
		: id === 'mbx_send' ? page.send : id === 'mbx-compose' ? panel
		: id in fields ? { get value() { return fields[id]; }, set value(v) { fields[id] = v; }, focus() {} } : null;
	const document = {
		getElementById: el, querySelector: () => null,
		execCommand: (cmd, ui, html) => { page.html += html.replace(/src="[^"]*" data-mbx-cid="([^"]*)"/, 'src="cid:$1"'); },
	};
	const errorBox = { appendChild() {}, set textContent(t) { page.error = t || null; }, set hidden(h) { if (h) page.error = null; } };
	const joineryApi = {
		reportLink: () => null,
		post: async (url, body) => {
			page.api.push([url, body]);
			if (url === 'delete') delete server.drafts[body.draft_id];
			if (url !== 'get') return {};
			if (server.unreachable) throw new Error('No answer.');
			if (server.gone && !server.drafts[body.draft_id]) { await server.sendHold; throw Object.assign(new Error('It was sent elsewhere.'), { status: 422, data: { reason: server.gone } }); }
			const said = await server.reads[body.draft_id];
			return said || { draft_id: body.draft_id, alias_id: 7, mode: 'new', to: 'dora@x.example', subject: 'Kept', body_html: server.drafts[body.draft_id].body,
				attachments: [], inline: [], fortress: page.level === 'fortress' };
		},
		postForm: async (url, body) => {
			const files = body.getAll('attachments[]');
			if (url === 'send') {
				if (server.sendHold) await server.sendHold;
				const said = server.sendAnswer && server.sendAnswer(body);
				if (said) return said;
				const draft = server.drafts[body.get('draft_id')];
				// The server holds a plain draft's files readable, and none of a sealed one's.
				const held = draft && page.level === 'standard' ? draft.files : [];
				server.sent.push({ to: body.get('to'), body: body.get('body_html'), source: body.get('source_id'),
					files: held.concat(files.map(f => f.name)).sort().join('+'), inline: Object.keys(JSON.parse(body.get('inline_manifest') || '{}')) });
				delete server.drafts[body.get('draft_id')];
				return { sent: true, outbound_id: server.sent.length };
			}
			server.saves++;
			await server.hold;
			const answer = server.answer && server.answer(body, files);
			if (answer) return answer;
			if (body.get('draft_id') && !server.drafts[body.get('draft_id')]) throw new Error('That draft no longer exists.');
			const id = body.get('draft_id') || newId();
			const held = server.drafts[id] || { files: [] };
			for (const f of files) if (f.name.includes('big')) throw new Error('An attachment exceeds the per-file size limit.');
			if (!body.get('words_saved')) held.body = body.get('body_html');
			const inline = JSON.parse(body.get('inline_manifest') || '{}');
			for (const f of files) { held.files.push(f.name); server.stored.push(f.name); }
			held.inline = Object.assign(held.inline || {}, inline);
			server.drafts[id] = held;
			return { draft_id: id, attachments: held.files.filter(n => !Object.values(held.inline).includes(n)).map((n, i) => ({ id: i + 1, filename: n, size_bytes: 5 })) };
		},
	};
	// The sealed save (mailbox_fortress.js): it makes the draft, then saves the words and the new parts, and `keep`
	// names every other part the draft still has.
	const MailboxFortress = {
		newDraftState: () => ({ id: null, parts: [] }),
		saveDraft: async (d, c) => {
			server.saves++;
			await server.hold;
			if (!d.id) { d.id = newId(); server.drafts[d.id] = { files: [], parts: [] }; }
			await null;
			const held = server.drafts[d.id];
			if (!held) throw new Error('That draft no longer exists.');
			const added = c.files.map(f => ({ file: f, inline: false })).concat(c.inline.map(im => ({ file: im.file, inline: true, content_id: im.localId })));
			for (const a of added) if (a.file.name.includes('big')) throw new Error('An attachment exceeds the per-file size limit.');
			held.body = c.body_html;
			held.parts = held.parts.filter(p => c.keep.includes(p.mime_part));
			for (const a of added) {
				server.stored.push(a.file.name);
				held.parts.push({ mime_part: 'draft:' + server.stored.length, filename: a.file.name, inline: a.inline, content_id: a.content_id, size: 5 });
			}
			held.files = held.parts.map(p => p.filename);
			d.parts = held.parts.slice();
			d.dek = true;
		},
		openDraft: async data => { await page.unsealing; return { fields: data, d: { id: data.draft_id, parts: [], dek: true } }; },
		// The files of a draft that was sent or deleted go with it.
		draftFiles: async (d, keep) => { if (!server.drafts[d.id]) throw new Error('An attachment of this draft could not be fetched.'); return d.parts.filter(p => !p.inline && keep.includes(p.mime_part)).map(p => new File(['x'], p.filename)); },
	};
	const reader = new Function('document', 'window', 'CFG', 'alert', 'setTimeout', 'clearTimeout', 'joineryApi', 'page', '$', 'URL', 'MailboxFortress', 'confirm', `
		var state = { mailboxes: [], draftAlias: 7, draftsView: false };
		function composerHtml() { return page.html; }
		function composerText() { return page.html; }
		function quoteMode() { return 'in_body'; }
		function quoteTimeZone() { return 'UTC'; }
		function composeHidden() { return page.closed; }
		function mailboxFor() { return { security_level: page.level }; }
		function fortressReady() { return true; }
		function addressForAlias() { return 'me@x.example'; }
		function clearComposer() { page.html = ''; inlineImages = []; }
		function clearPendingFiles() { pendingFiles = []; refusedFiles = []; }
		function extractEmail(a) { return a; }
		function senderName(a) { return a; }
		function splitAddrs(a) { return a ? a.split(', ') : []; }
		function ensurePrefix(subject, prefix) { return prefix + ' ' + subject; }
		var quotePlaced = null, quoteInDraft = false, threadLoad = 0;
		function el() { return { appendChild() {}, addEventListener() {} }; }
		function enterHistory() {} function syncQuoteToggle() {} function revokeInlineUrls() {}
		function setComposerHtml(html) { page.html = html; } function rewriteInlineCids(html) { return html; }
		function composeSource() { return Promise.resolve(null); }
		function setCc() {} function resetBcc() {} function insertSignature() {} function loadContacts() {}
		function showSendPreflight() {} function setComposeContext() {} function populateFromSelect() {}
		function placeQuote() {} function fmtTime() { return ''; }
		function renderAttachStrip() {}
		function updateRichPlaceholder() {}
		function refreshMailboxes() {}
		function refreshThreads() {}
		function closeThread() { page.threadsClosed++; closeCompose(); parkCompose(); state.threadKey = null; }
		function apiGet() { return page.repaint || Promise.resolve({ messages: [] }); }
		function fortressThread(data) { return data; }
		function renderThread() { page.repaints++; parkCompose(); }
		function markShownRead() {}
		async function unlockVault() { page.api.push(['unlock']); return page.unlocks; }
		function fmtBytes(n) { return n + ' bytes'; }
		${code}
		return { openDraft, closeThread, state, markDraftDirty, autosaveDraft, addFiles, insertInlineImage, closeCompose, showComposeError, openCompose, openComposeNew,
			parkCompose, closeByWriter, submit: () => submitCompose({ preventDefault() {} }),
			pending: () => pendingFiles.map(f => f.name), refused: () => refusedFiles };
	`)(document, { joineryApi, addEventListener: (name, fn) => { page.on[name] = fn; } },
		{ draftGetUrl: 'get', draftSaveUrl: 'save', draftDeleteUrl: 'delete', sendUrl: 'send', threadUrl: 'thread', maxFiles: 4, maxFileBytes: 1000, maxTotalBytes: 2000 },
		text => page.alerts.push(text), fn => { page.timers.push(fn); return page.timers.length; }, () => { page.timers.length = 0; },
		joineryApi, page, sel => sel === '#mbx-compose-error' ? errorBox : (sel === '#mbx-compose' ? panel
			: (sel === '#mbx-compose-title' ? {} : sel === '#mbx-thread' ? { appendChild(n) { page.under = n; }, classList: { add() {} } } : (['.mbx-main', '#mbx-reader', '#mbx-read-pane'].includes(sel) ? { appendChild() {}, classList: { add() {} } } : null))),
		{ createObjectURL: () => 'blob:x' }, MailboxFortress, text => { page.asked.push(text); return page.says; });
	return { page, server, fields, panel, ...reader,
		save: sync => new Promise(done => reader.autosaveDraft(!!sync, done)),
		only: () => Object.values(server.drafts)[0] || {},
		type: text => { page.html = text; reader.markDraftDirty(); },
		drafts: () => Object.values(server.drafts).map(d => [d.body, d.files.join('+')]),
		// Saves wait at the server's door until the returned function is called.
		pause: () => { let go; server.hold = new Promise(r => { go = r; }); return () => { server.hold = null; go(); }; } };
}
const file = (name, size = 5) => new File(['x'.repeat(size)], name, { type: 'application/octet-stream' });
const image = (name, size = 5) => new File(['x'.repeat(size)], name, { type: 'image/png' });
const settle = () => new Promise(done => setTimeout(done, 5));

let passed = 0, failed = 0;
function ok(label, condition, detail) {
	console.log('  ' + (condition ? 'PASS' : 'FAIL') + ': ' + label + (condition ? '' : ' (got ' + JSON.stringify(detail) + ')'));
	if (condition) passed++; else failed++;
}

console.log('== a file the server refuses ==');
let c = compose();
c.addFiles([file('big.bin'), file('notes.txt')]);
c.page.html = 'the first words';
await c.save();
ok('the words are saved', c.only().body === 'the first words', c.server.drafts);
ok('and so is the other file', JSON.stringify(c.only().files) === '["notes.txt"]', c.only().files);
ok('the refused one stays with the compose', JSON.stringify(c.pending()) === '["big.bin"]', c.pending());
ok('the writer is told which, and why', /big\.bin/.test(c.page.error || '') && /per-file size limit/.test(c.page.error || ''), c.page.error);
c.page.html = 'the first words, and more';
c.markDraftDirty();
await c.save();
ok('later words are saved too, on the same draft', c.only().body === 'the first words, and more' && Object.keys(c.server.drafts).length === 1, c.server.drafts);
ok('a stored file is not sent twice', (c.only().files || []).length === 1, c.only().files);

console.log('== a pasted image the server refuses ==');
c = compose();
c.insertInlineImage(image('big.png'));
c.page.html += 'words under the picture';
await c.save();
ok('the words are saved', /words under the picture/.test(c.only().body || ''), c.server.drafts);
ok('the writer is told', /pasted image/.test(c.page.error || '') && /per-file size limit/.test(c.page.error || ''), c.page.error);
c.page.html = 'the picture taken out';
c.markDraftDirty();
await c.save();
ok('taken out of the body, it is no longer sent', c.only().body === 'the picture taken out' && c.page.error === null, [c.only().body, c.page.error]);

console.log('== over a limit before it is sent ==');
c = compose();
c.insertInlineImage(image('huge.png', 1001));
ok('a pasted image over the per-file limit is refused at once, saying why',
	c.page.html === 'words' && c.refused().length === 1 && c.refused()[0].name === 'huge.png' && /per-file limit/.test(c.refused()[0].why), [c.page.html, c.refused()]);
c.insertInlineImage(image('a.png', 900));
c.insertInlineImage(image('b.png', 900));
c.addFiles([file('c.txt', 900)]);
ok('pasted images count towards the total', c.pending().length === 0 && /total limit/.test((c.refused()[1] || {}).why || ''), [c.pending(), c.refused()]);
c.page.html = 'words';
c.addFiles([file('c.txt', 900)]);
ok('and no longer once they are deleted', c.pending().length === 1, c.pending());

console.log('== a save that is refused whole ==');
c = compose();
c.server.answer = () => ({ locked: true, message: 'Unlock your vault to save this draft with attachments.' });
c.markDraftDirty();
await c.save();
ok('a locked vault is shown', /could not be saved/.test(c.page.error || '') && /Unlock your vault/.test(c.page.error || ''), c.page.error);
ok('and the draft still counts as unsaved', c.state.draftDirty === true, c.state.draftDirty);
c.server.answer = null;
await c.save();
ok('the next save that works takes the message away', c.page.error === null && c.state.draftDirty === false, [c.page.error, c.state.draftDirty]);
c.showComposeError('Add at least one recipient.');
await c.save();
ok('but not one about something else', c.page.error === 'Add at least one recipient.', c.page.error);
c = compose();
c.server.answer = () => { throw new Error('You were signed out.'); };
c.markDraftDirty();
c.closeCompose(false);
await settle();
ok('a compose closed meanwhile says so too', c.page.alerts.length === 1 && /could not be saved: You were signed out/.test(c.page.alerts[0]), c.page.alerts);
c = compose();
c.server.answer = () => { throw new Error('x'); };
await c.save(true);
ok('the save made as the page goes away says nothing', c.page.error === null && c.page.alerts.length === 0, [c.page.error, c.page.alerts]);

console.log('== while a save runs ==');
c = compose();
c.addFiles([file('notes.txt')]);
let release;
c.server.hold = new Promise(r => { release = r; });
c.page.timers.length = 0;
let saving = c.save();
c.page.html = 'written while it ran';
c.markDraftDirty();
c.page.timers.pop()();                 // the timer finds a save running
c.page.timers.length = 0;
c.server.hold = null; release();
await saving;
ok('words written meanwhile are still to be saved', c.state.draftDirty === true && c.page.timers.length === 1, [c.state.draftDirty, c.page.timers.length]);
c.page.timers.pop()();
await settle();
ok('and are, by the next one', c.only().body === 'written while it ran' && c.state.draftDirty === false, c.server.drafts);

c = compose();
await c.save();
c.addFiles([file('one.txt'), file('two.txt')]);
c.server.hold = new Promise(r => { release = r; });
saving = c.save();
c.closeCompose(true);
c.server.hold = null; release();
await saving; await settle();
ok('a discarded draft stays discarded, and its running save says nothing',
	Object.keys(c.server.drafts).length === 0 && c.page.alerts.length === 0 && c.server.saves === 2, [c.server, c.page.alerts]);

for (const level of ['standard', 'fortress']) {
	const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
	console.log('== leaving while a save runs: ' + level + ' ==');
	// The words are saved, one file is stored, the next is uploading.
	const uploading = async (...files) => {
		const x = compose(level);
		x.type('first words');
		x.addFiles(files);
		let calls = 0, reached, go;
		const at = new Promise(r => { reached = r; });
		Object.defineProperty(x.server, 'hold', { get() { if (++calls === 3) { reached(); return new Promise(r => { go = r; }); } return null; } });
		x.saving = x.save();
		await at;
		x.go = () => { Object.defineProperty(x.server, 'hold', { value: null, writable: true }); go(); };
		return x;
	};

	c = await uploading(file('one.txt'), file('two.txt'));
	c.type('first words and the last ones');
	c.closeCompose(false);
	c.go(); await settle();
	ok('closed: the last words are saved, on the same draft, with its files', same(c.drafts(), [['first words and the last ones', 'one.txt+two.txt']]), c.drafts());
	ok('each file is stored once', same(c.server.stored, ['one.txt', 'two.txt']), c.server.stored);
	ok('and nothing is said', c.page.alerts.length === 0, c.page.alerts);

	c = await uploading(file('one.txt'), file('two.txt'));
	c.closeCompose(false);
	c.go(); await settle();
	ok('closed with nothing written since: the running save is enough', c.server.saves === 3 && same(c.drafts(), [['first words', 'one.txt+two.txt']]), [c.server.saves, c.drafts()]);

	c = await uploading(file('one.txt'), file('big.bin'));
	c.type('first words and the last ones');
	c.addFiles([file('three.txt')]);
	c.closeCompose(false);
	c.go(); await settle();
	ok('a refused file does not cost the last words', c.only().body === 'first words and the last ones', c.drafts());
	ok('nor a file added meanwhile', c.only().files.join('+') === 'one.txt+three.txt', c.drafts());
	ok('and is said once, by its name', c.page.alerts.length === 1 && /^big\.bin is not saved/.test(c.page.alerts[0]) && /per-file size limit/.test(c.page.alerts[0]), c.page.alerts);

	c = compose(level);
	c.type('words with files');
	c.addFiles([file('one.txt'), file('big.bin'), file('three.txt')]);
	await c.save();
	ok('a refused file does not cost the one after it', c.only().files.join('+') === 'one.txt+three.txt' && same(c.pending(), ['big.bin']), [c.drafts(), c.pending()]);
	ok('and is named', /^big\.bin is not saved with this draft/.test(c.page.error || ''), c.page.error);

	c = await uploading(file('one.txt'), file('two.txt'));
	c.type('first words and the last ones');
	c.openComposeNew();
	c.type('another letter');
	const other = c.save();
	c.go(); await other; await settle();
	ok('a new message started in its place: both are saved, each on its own', same(c.drafts().sort(), [['another letter', ''], ['first words and the last ones', 'one.txt+two.txt']]), c.drafts());

	c = compose(level);
	c.type('typed a moment ago');
	c.openCompose('reply', { subject: 'S' }, { id: 5, sender: 'bob@x.example', alias_id: 7 });
	await settle();
	ok('a reply opened over unsaved words saves them', same(c.drafts(), [['typed a moment ago', '']]), c.drafts());

	c = compose(level);
	c.type('typed, then sent at once');
	c.submit();
	c.openComposeNew();
	await settle();
	ok('one that is being sent is not saved as a draft as well', same(c.drafts(), []), c.drafts());

	c = compose(level);
	c.type('first');
	release = c.pause();
	saving = c.save();
	c.type('first, and last');
	c.page.closed = true;                  // another conversation opened: hidden, not closed
	release(); await saving; await settle();
	ok('hidden while it ran: a save of the last words is still to come', c.state.draftDirty === true && c.page.timers.length === 1, [c.state.draftDirty, c.page.timers.length]);
	c.openCompose('reply', { subject: 'S' }, { id: 5, sender: 'bob@x.example', alias_id: 7 });
	await settle();
	ok('or comes at once when another compose takes its place', same(c.drafts(), [['first, and last', '']]), c.drafts());
	ok('which is put under the conversation it answers', c.page.under === c.panel && c.panel.hidden === false, [!!c.page.under, c.panel.hidden]);

	c = compose(level);
	c.type('first');
	release = c.pause();
	saving = c.save();
	c.type('first and last');
	c.closeCompose(false);
	release(); await saving; await settle();
	ok('closed during the very first save: one draft, the last words', same(c.drafts(), [['first and last', '']]), c.drafts());

	console.log('== discarding while a save runs: ' + level + ' ==');
	c = compose(level);
	c.type('never mind');
	c.addFiles([file('one.txt')]);
	release = c.pause();
	saving = c.save();
	c.closeCompose(true);
	release(); await saving; await settle();
	ok('the first save: no draft is left', same(c.drafts(), []) && c.page.api.length === 1, [c.drafts(), c.page.api]);
	ok('its file is not uploaded, and nothing is said', c.server.stored.length === 0 && c.page.alerts.length === 0, [c.server.stored, c.page.alerts]);

	c = await uploading(file('one.txt'), file('two.txt'), file('three.txt'));
	c.closeCompose(true);
	c.go(); await settle();
	ok('a later one: no draft is left, no more files go up, nothing is said',
		same(c.drafts(), []) && !c.server.stored.includes('three.txt') && c.page.alerts.length === 0, [c.drafts(), c.server.stored, c.page.alerts]);
}

for (const level of ['standard', 'fortress']) {
	const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
	const reply = x => x.openCompose('reply', { subject: 'S' }, { id: 5, sender: 'bob@x.example', alias_id: 7 });
	const letter = { to: 'ann@x.example', body: 'the letter', source: '', files: 'one.txt+two.txt', inline: [] };
	// A letter with two files, being saved: Send is pressed while they go up.
	const waiting = async () => {
		const x = compose(level);
		x.type('the letter');
		x.addFiles([file('one.txt'), file('two.txt')]);
		x.go = x.pause();
		x.save();
		x.submit();
		await settle();
		return x;
	};
	console.log('== Send pressed while a file goes up: ' + level + ' ==');
	c = await waiting();
	ok('it waits, and the button says so', c.server.sent.length === 0 && c.page.send.disabled && /Saving/.test(c.page.send.textContent), c.page.send);
	c.submit();
	c.go(); await settle();
	ok('then goes once, whole, and its compose closes', same(c.server.sent, [letter]) && c.page.closed && same(c.drafts(), []), [c.server.sent, c.drafts()]);

	c = await waiting();
	reply(c);
	ok('a reply opened meanwhile has a Send button of its own', !c.page.send.disabled && c.page.send.textContent === 'Send', c.page.send);
	c.go(); await settle();
	ok('the message goes, whole, and nothing else does', same(c.server.sent, [letter]), c.server.sent);
	ok('no draft of it is left', same(c.drafts(), []), c.drafts());
	ok('the reply stays open as it was', !c.page.closed && c.fields.mbx_to === 'bob@x.example' && String(c.fields.mbx_source_id) === '5', [c.page.closed, c.fields]);

	c = await waiting();
	c.type('the letter, and a last word');
	c.openComposeNew();
	c.fields.mbx_to = 'carl@x.example';
	c.type('another letter');
	c.addFiles([file('three.txt')]);
	c.submit();
	c.go(); await settle();
	ok('a second message sent meanwhile: each goes once, with its own words and files', same(c.server.sent.map(m => [m.to, m.body, m.files]).sort(),
		[['ann@x.example', 'the letter, and a last word', 'one.txt+two.txt'], ['carl@x.example', 'another letter', 'three.txt']]), c.server.sent);

	c = compose(level);
	c.type('the letter');
	c.addFiles([file('one.txt')]);
	await c.save();                        // on the draft already
	c.addFiles([file('two.txt')]);
	c.go = c.pause();
	c.save(); c.submit();
	reply(c);
	c.go(); await settle();
	ok('a file its draft held before goes with it, once', same(c.server.sent, [letter]) && same(c.drafts(), []), [c.server.sent, c.drafts()]);

	c = compose(level);
	reply(c);
	c.type('an answer');
	c.insertInlineImage(image('pic.png'));
	c.go = c.pause();
	c.save(); c.submit();
	c.state.threadKey = 'another';
	c.parkCompose();                       // another conversation is opened
	c.go(); await settle();
	ok('a conversation opened meanwhile: the reply goes to who it answers, with its picture',
		c.server.sent.length === 1 && c.server.sent[0].to === 'bob@x.example' && c.server.sent[0].source === '5' && /pic\.png$/.test(c.server.sent[0].files), c.server.sent);
	ok('and the conversation is not repainted', c.page.repaints === 0 && c.page.threadsClosed === 0, [c.page.repaints, c.page.threadsClosed]);

	c = await waiting();
	c.closeByWriter(false);
	c.go(); await settle();
	ok('closed by its writer: nothing goes, it is a draft, and that is said', c.server.sent.length === 0
		&& same(c.drafts(), [['the letter', 'one.txt+two.txt']]) && /not sent/.test(c.page.alerts.join()) && /Drafts/.test(c.page.alerts.join()), [c.server.sent, c.drafts(), c.page.alerts]);
	c = await waiting();
	c.closeByWriter(true);
	c.go(); await settle();
	ok('discarded: nothing goes, and no draft is left', c.server.sent.length === 0 && same(c.drafts(), []) && c.page.alerts.length === 0, [c.server.sent, c.drafts(), c.page.alerts]);

	c = await waiting();
	reply(c);
	c.type('a reply begun');
	const asks = () => { c.state.draftDirty = false; return c.page.leave(); };
	ok('the browser asks before the page goes with a message on its way', asks() === true, false);
	c.server.sendAnswer = () => { throw Object.assign(new Error('The server refused it.'), { status: 400 }); };
	c.go(); await settle();
	ok('one that fails is a draft again, whole', same(c.drafts(), [['the letter', 'one.txt+two.txt']]), c.drafts());
	ok('its writer is told once, and the reply is left alone', c.page.alerts.length === 1 && /Not sent: The server refused it\. The message is in Drafts/.test(c.page.alerts[0])
		&& c.page.error === null && !c.page.closed && c.page.html === 'a reply begun', [c.page.alerts, c.page.error, c.page.closed, c.page.html]);
	ok('and the page may go', asks() === false, true);

	c = compose(level);
	c.type('the letter');
	c.addFiles([file('one.txt')]);
	c.server.sendHold = new Promise(r => { c.go = () => { c.server.sendHold = null; r(); }; });
	c.submit();                            // before any save of it
	await settle();
	ok('its compose still open: the browser asks just the same', c.page.leave() === true, false);
	await settle();
	ok('and nothing is saved while the writer may stay', same(c.drafts(), []), c.drafts());
	c.go(); await settle();
	ok('one who stays has the letter sent and no draft beside it', c.server.sent.length === 1 && same(c.drafts(), []), [c.server.sent, c.drafts()]);
	c = compose(level);
	c.type('the letter');
	c.server.sendHold = new Promise(() => {});
	c.submit();
	await settle();
	c.page.leave(); c.page.on.pagehide();
	await settle();
	ok('one who goes keeps the words: the send may be cut off', same(c.drafts(), [['the letter', '']]), c.drafts());
	c = compose(level);
	c.type('no send at all');
	ok('with none on its way the page goes unasked, and its words are saved', c.page.leave() === false, true);
	c.page.on.pagehide();
	await settle();
	ok('once', same(c.drafts(), [['no send at all', '']]) && c.server.made === 1, [c.drafts(), c.server.made]);

	console.log('== a draft sent or deleted elsewhere: ' + level + ' ==');
	const refusal = reason => body => { if (body.get('draft_id')) throw Object.assign(new Error('It was sent elsewhere.'), { status: 422, data: { reason } }); };
	const gone = async reason => {
		const x = compose(level);
		x.type('the letter');
		x.addFiles([file('one.txt')]);
		x.insertInlineImage(image('pic.png'));
		await x.save();
		x.server.drafts = {};              // sent, or deleted, in another window
		x.server.gone = reason;
		x.server.sendAnswer = refusal(reason);
		x.page.timers.length = 0;
		return x;
	};
	for (const reason of ['draft_sent', 'draft_gone']) {
		c = await gone(reason);
		const typed = c.page.html;
		c.submit(); await settle();
		ok(reason + ': nothing goes, the writer is told why, and what is typed stays', c.server.sent.length === 0 && !c.page.closed && c.page.html === typed
			&& /It was sent elsewhere\./.test(c.page.error || '') && /still here/.test(c.page.error || ''), [c.server.sent, c.page.error, c.page.html]);
		ok('the file kept only with that draft is named, the picture held here is not', /attach again: one\.txt\.$/.test(c.page.error || ''), c.page.error);
		ok('nobody wrote since, so no new draft is made', c.page.timers.length === 0 && c.state.draftId === null && same(c.drafts(), []), [c.page.timers.length, c.state.draftId, c.drafts()]);
		c.page.says = false;
		c.submit(); await settle();
		ok('Send pressed again asks first, and no means no', c.page.asked.length === 1 && /as a new message/.test(c.page.asked[0]) && c.server.sent.length === 0, [c.page.asked, c.server.sent]);
		c.page.says = true;
		c.submit(); await settle();
		ok('yes sends it once as a new message, with the picture', c.server.sent.length === 1 && c.server.sent[0].body === typed && /^[^+]*pic\.png$/.test(c.server.sent[0].files) && c.page.closed, [c.server.sent, c.page.closed]);
	}
	if (level === 'fortress') {
		c = await gone('draft_gone');
		c.server.unreachable = true;
		c.submit(); await settle();
		ok('its files are gone and nobody can say why: that is what is said, and the compose keeps its draft',
			c.page.error === 'An attachment of this draft could not be fetched.' && c.server.sent.length === 0 && c.state.draftId !== null, [c.page.error, c.state.draftId]);
	}
	c = await gone('draft_gone');
	c.type('the letter, and more');
	c.submit(); await settle();
	c.server.answer = null;
	c.page.timers.pop()(); await settle();
	ok('words not saved before are saved, as a draft of their own', same(c.drafts().map(d => d[0]), ['the letter, and more']) && c.state.draftId !== null, c.drafts());
	c = await gone('draft_sent');
	c.type('the letter');
	c.server.sendHold = new Promise(r => { c.go = () => { c.server.sendHold = null; r(); }; });
	c.submit(); await settle();
	c.openComposeNew();                    // left before the answer came
	c.go(); await settle();
	ok('left meanwhile: its words are kept as a draft of their own and the writer is told once, without alarm', same(c.drafts().map(d => d[0]), ['the letter'])
		&& c.page.alerts.length === 1 && /^It was sent elsewhere\. The message is in Drafts/.test(c.page.alerts[0]), [c.drafts(), c.page.alerts]);

	console.log('== a compose opened while a send runs: ' + level + ' ==');
	const posted = async (x = compose(level)) => {
		x.type('the letter');
		x.addFiles([file('one.txt'), file('two.txt')]);
		let go; x.server.sendHold = new Promise(r => { go = r; }); x.go = () => { x.server.sendHold = null; go(); };
		x.submit();
		await settle();
		return x;
	};
	c = await posted();
	c.type('the letter, touched while it goes');
	c.page.timers.splice(0).forEach(fn => fn());
	await settle();
	ok('no draft is saved beside it', c.server.saves === 0, c.server.saves);
	reply(c);
	c.type('a reply begun');
	c.go(); await settle();
	ok('its end leaves the other open, words and all', !c.page.closed && c.page.html === 'a reply begun' && c.fields.mbx_to === 'bob@x.example' && !c.page.send.disabled,
		[c.page.closed, c.page.html, c.fields.mbx_to]);
	ok('it went once and left no draft', same(c.server.sent, [letter]) && same(c.drafts(), []), [c.server.sent, c.drafts()]);

	c = compose(level);
	c.state.threadKey = 'mine';
	c = await posted(c);
	let show; c.page.repaint = new Promise(r => { show = r; });
	c.go(); await settle();
	ok('its own compose closes', c.page.closed, c.page.closed);
	c.openCompose('reply', { subject: 'S' }, { id: 6, sender: 'bob@x.example', alias_id: 7 });
	show({ messages: [] }); await settle();
	ok('a reply opened while the conversation is read again stays open', !c.page.closed, c.page.closed);

	c = await posted();
	c.server.sendAnswer = () => { throw Object.assign(new Error('The server refused it.'), { status: 400 }); };
	c.go(); await settle();
	ok('one that fails in its own compose says so there', c.page.error === 'The server refused it.' && !c.page.closed && !c.page.send.disabled && c.page.alerts.length === 0, [c.page.error, c.page.alerts]);

	c = await posted();
	reply(c);
	c.type('a reply begun');
	let locked = true;
	c.server.sendAnswer = () => { if (!locked) return null; locked = false; return { locked: true }; };
	c.go(); await settle();
	ok('a locked vault: opened, and the same message goes, not the one on screen', same(c.server.sent, [letter]) && !c.page.closed && c.page.html === 'a reply begun', [c.server.sent, c.page.html]);
	c = await posted();
	c.page.unlocks = false;
	c.server.sendAnswer = () => ({ locked: true });
	c.openComposeNew();
	c.go(); await settle();
	ok('and left locked, it is a draft and says so', c.server.sent.length === 0 && same(c.drafts(), [['the letter', 'one.txt+two.txt']]) && /Not sent: Unlock is needed/.test(c.page.alerts.join()), [c.drafts(), c.page.alerts]);
}

for (const level of ['standard', 'fortress']) {
	const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
	console.log('== opening a draft: ' + level + ' ==');
	// Two drafts in the list; the first is slow to load.
	const listed = () => {
		const x = compose(level);
		x.server.drafts = { 7: { body: 'draft seven', files: [], parts: [] }, 8: { body: 'draft eight', files: [], parts: [] } };
		x.page.closed = true; x.page.html = '';
		x.state.draftsView = true; x.state.threadKey = null;
		x.server.reads[7] = new Promise((r, no) => { x.go = r; x.fail = no; });
		return x;
	};
	const shown = x => [x.page.closed, x.page.html, x.state.draftId];

	c = listed();
	c.openDraft(7); await settle();
	c.go(); await settle();
	ok('it opens, with its words and its id', same(shown(c), [false, 'draft seven', '7']), shown(c));

	c = listed();
	c.openDraft(7); await settle();
	c.openComposeNew();
	c.type('a new letter');
	c.go(); await settle();
	ok('a message begun while it loads stays, words and all', same([c.page.closed, c.page.html], [false, 'a new letter']) && c.state.draftId !== '7', shown(c));
	await c.save(); await settle();
	ok('and is saved as itself, not over the draft', c.server.drafts[7].body === 'draft seven' && c.drafts().some(d => d[0] === 'a new letter'), c.drafts());

	c = listed();
	c.openDraft(7); await settle();
	c.openDraft(8); await settle();
	c.go(); await settle();
	ok('another draft opened meanwhile stays, though this one comes last', same(shown(c), [false, 'draft eight', '8']), shown(c));

	c = listed();
	c.openDraft(7); await settle();
	c.state.threadKey = 'a conversation';
	c.parkCompose();
	c.go(); await settle();
	ok('so does a conversation', c.page.closed && c.state.draftId === null, shown(c));

	c = listed();
	c.openDraft(7); await settle();
	c.closeThread();                       // another mailbox, another view, a search
	c.go(); await settle();
	ok('and a list gone to', c.page.closed && c.state.draftId === null, shown(c));

	c = listed();
	c.openDraft(7); await settle();
	c.openComposeNew();
	c.fail(new Error('gone')); await settle();
	ok('one that would not load says nothing by then', c.page.alerts.length === 0 && !c.page.closed, c.page.alerts);
	c = listed();
	c.openDraft(7); await settle();
	c.fail(new Error('gone')); await settle();
	ok('and says so while it is still wanted', /could not be opened/.test(c.page.alerts.join()), c.page.alerts);

	if (level === 'fortress') {
		c = listed();
		let unseal; c.page.unsealing = new Promise(r => { unseal = r; });
		c.openDraft(7); c.go(); await settle();
		c.openComposeNew();
		c.type('a new letter');
		unseal(); await settle();
		ok('a message begun while it is unsealed stays too', c.page.html === 'a new letter' && c.state.draftId !== '7' && !c.state.fortressDraft?.dek, shown(c));
	}

	c = listed();
	c.openComposeNew();
	c.type('typed before the click');
	c.openDraft(7);
	ok('a compose with words is closed at the click: nothing can be typed where the draft will be', c.page.closed, shown(c));
	c.go(); await settle();
	ok('its words are a draft of their own', same(shown(c), [false, 'draft seven', '7']) && same(c.drafts().map(d => d[0]).sort(), ['draft eight', 'draft seven', 'typed before the click']), c.drafts());
}

/**
 * The reading pane: the reader's own code for opening, painting, reopening and
 * closing a conversation, over a small page. Whatever else that code names is
 * there and does nothing.
 */
function readingPane() {
	const node = (tag, cls, text) => ({ tag, cls: cls || '', text: text || '', children: [], hidden: false, parent: null, on: {},
		classList: { add() {}, remove() {}, contains: () => false }, set scrollTop(v) {}, scrollIntoView() {},
		get firstChild() { return this.children[0] || null; },
		set innerHTML(html) { this.children.forEach(n => { n.parent = null; }); this.children = []; this.text = html; },
		appendChild(n) { return this.insertBefore(n, null); },
		insertBefore(n, before) {
			if (n.parent) n.parent.children = n.parent.children.filter(x => x !== n);
			n.parent = this;
			this.children.splice(before ? this.children.indexOf(before) : this.children.length, 0, n);
			return n;
		},
		addEventListener(name, fn) { this.on[name] = fn; } });
	const main = node('main'), pane = node('pane'), panel = node('compose'), other = node('other');
	main.appendChild(pane); main.appendChild(panel); panel.hidden = true;
	const words = n => [n.text].concat(n.children.map(words)).join(' ');
	const page = { asked: [], read: [], cards: [], vault: null };
	const known = {
		document: { querySelectorAll: () => [], querySelector: () => null, getElementById: id => id === 'mbx-compose' ? panel : other },
		$: sel => ({ '#mbx-thread': pane, '#mbx-compose': panel, '.mbx-main': main })[sel] || other,
		el: node, CFG: { threadUrl: 'thread' },
		state: { threadKey: null, aliasId: 7, messages: [], draftsView: false },
		// Each conversation answers when the check says so.
		apiGet: url => new Promise((yes, no) => { page.asked.push({ yes, no }); }),
		fortressThread: data => data, fortressReady: () => false, unlockVault: () => page.vault,
		threadSubject: t => t.subject, lastInboundOrLast: list => list[0], messageBlock: m => node('message', '', m.words),
		errorRow: text => node('li', '', text), toolBtn: () => node('button'), buildFolderControl: () => null,
		threadStarBtn: () => node('button'), replyChip: text => node('button', '', text),
		apiAction: async a => { page.read.push(a.threadKey); }, loadSenderContext: list => { page.cards.push(list[0].words); },
		readBudgetPaused: () => false, closeCompose: () => { panel.hidden = true; }, composeSend: null,
	};
	const scope = new Proxy(known, { has: (o, name) => name !== 'known' && !(name in globalThis), get: (o, name) => name === Symbol.unscopables ? undefined
		: name in o ? o[name] : () => {} });
	const reader = new Function('known', `with (known) { return (function () {
		${slice('	// Raised whenever the reading pane', '	// The read budget (mail_access_hardening')}
		${slice('function renderThread(', '	// Whether a message can be answered from here')}
		${slice('function canReplyTo(', '	// The message blocks alone')}
		${slice('function showDraftComposer(', '	function populateComposerFromDraft(')}
		${slice('function composeHidden()', '	// The compose error on screen')}
		${slice('function reopenCurrentThread()', '	// ---- browser history')}
		return { openThread, closeThread, reopenCurrentThread, showDraftComposer };
	})(); }`)(scope);
	const chips = () => pane.children.find(n => n.cls === 'mbx-reply-actions');
	const thread = name => ({ thread_key: name, subject: 'About ' + name, unread_count: 1 });
	return { page, pane, panel, chips, ...reader, state: known.state, open: name => reader.openThread(thread(name), null),
		answer: (i, name, more) => { page.asked[i].yes(Object.assign({ messages: [{ words: 'words of ' + name, alias_id: 7 }] }, more)); return settle(); },
		fail: i => { page.asked[i].no(new Error('gone')); return settle(); },
		shows: () => (/About \w+|Loading|Could not open/.exec(words(pane)) || [''])[0], says: text => words(pane).includes(text), node };
}
{
	console.log('== opening a conversation ==');
	let r = readingPane();
	r.open('Ann');
	ok('it says it is loading (precondition)', r.shows() === 'Loading', r.shows());
	await r.answer(0, 'Ann');
	ok('it is shown, marked read, with the compose under it, closed', r.shows() === 'About Ann' && r.says('words of Ann') && r.page.read.join() === 'Ann'
		&& r.panel.hidden && r.pane.children[r.pane.children.length - 1] === r.panel, [r.shows(), r.page.read]);

	ok('with the reply buttons, which nothing hides', !!r.chips() && r.chips().hidden === false, r.chips()?.hidden);

	r = readingPane();
	r.open('Ann'); r.open('Bob');
	await r.answer(1, 'Bob'); await r.answer(0, 'Ann');
	ok('another conversation opened meanwhile stays, though this one comes last', r.shows() === 'About Bob' && !r.says('words of Ann'), r.shows());
	ok('and this one is not marked read, nor is its sender shown', r.page.read.join() === 'Bob' && r.page.cards.join() === 'words of Bob', [r.page.read, r.page.cards]);

	r = readingPane();
	r.open('Ann'); r.open('Bob');
	await r.fail(0);
	ok('one that would not load says nothing by then', r.shows() === 'Loading', r.shows());
	await r.fail(1);
	ok('and says so while it is still wanted', r.shows() === 'Could not open', r.shows());

	r = readingPane();
	r.open('Ann'); r.closeThread();        // Back, another mailbox, another view, a search
	await r.answer(0, 'Ann');
	ok('a list gone to stays', r.shows() === '' && r.page.read.length === 0 && r.state.messages.length === 0, [r.shows(), r.page.read]);

	r = readingPane();
	r.open('Ann');
	r.showDraftComposer({ subject: 'About drafts' }); r.panel.hidden = false;
	await r.answer(0, 'Ann');
	ok('so does a draft, its compose open in the pane', r.shows() === 'About drafts' && !r.panel.hidden && r.panel.parent === r.pane, [r.shows(), r.panel.hidden]);

	r = readingPane();
	r.open('Ann');
	r.panel.hidden = false;                // New message
	const at = r.panel.parent;
	await r.answer(0, 'Ann');
	ok('a message begun while it loads stays open, and is not moved from under the cursor', !r.panel.hidden && r.panel.parent === at, [r.panel.hidden]);
	ok('with the conversation beside it, not a loading sign for good', r.shows() === 'About Ann' && r.says('words of Ann'), r.shows());
	ok('and no reply buttons while it is written', !!r.chips() && r.chips().hidden === true, r.chips()?.hidden);

	r = readingPane();
	r.open('Ann'); r.closeThread(); r.open('Ann');
	await r.answer(1, 'Ann');
	r.panel.hidden = false;                // a reply, under the conversation
	await r.answer(0, 'old Ann');
	ok('opened twice, the first load does not take a reply begun after the second away', !r.panel.hidden && r.panel.parent === r.pane && !r.says('old Ann'), [r.panel.hidden]);

	r = readingPane();
	r.open('Ann');
	r.reopenCurrentThread();               // the end of a send
	await r.answer(1, 'Ann');
	r.panel.hidden = false;
	await r.answer(0, 'old Ann');
	ok('nor does a load older than the repaint after a send', !r.panel.hidden && r.panel.parent === r.pane && !r.says('old Ann'), [r.panel.hidden]);

	r = readingPane();
	r.open('Ann');
	let unlock; r.page.vault = new Promise(done => { unlock = done; });
	await r.answer(0, 'Ann', { locked: true });
	const press = r.pane.children[0].children[1].on.click();
	r.open('Bob'); await r.answer(1, 'Bob');
	unlock(true); await press; await settle();
	ok('unlocked for one conversation, another opened meanwhile stays', r.shows() === 'About Bob' && r.page.asked.length === 2, [r.shows(), r.page.asked.length]);
}

console.log('== the page goes away while a save runs ==');
c = compose();
await c.save();
c.addFiles([file('one.txt')]);
release = c.pause();
saving = c.save();
c.type('the last words');
c.server.hold = null;                  // the page's own save does not wait behind the running one
await c.save(true);
ok('the last words go to the same draft at once, without the file', JSON.stringify(c.drafts()) === '[["the last words",""]]', c.drafts());
ok('and the compose, should the page stay, still counts as saving', c.state.draftSaving === true, c.state.draftSaving);
release(); await saving;

c = compose();
c.type('the first words');
c.addFiles([file('one.txt')]);
let calls = 0, up;
Object.defineProperty(c.server, 'hold', { get: () => ++calls === 2 ? new Promise(r => { up = r; }) : null });
saving = c.save();
await settle();                        // the words are saved, the file is on its way up
c.type('the last words');
await c.save(true);
up(); await saving;
ok('a file that is up after the last words leaves them, and is on the draft', JSON.stringify(c.drafts()) === '[["the last words","one.txt"]]', c.drafts());

console.log('== a link that names someone to write to ==');
const onLoad = slice("// A link from another feature (?open=N", "} else if (seed.oversight === 'needs_stepup'");
let address = '';
const opened = (CFG) => {
	const x = compose();
	x.closeCompose();
	const window = { location: { href: 'https://mail.example/profile/mailbox/mailbox?compose=bob%40far.example&box=7' },
		history: { state: null, replaceState: (s, t, url) => { address = String(url); } } };
	address = window.location.href;
	new Function('CFG', 'seed', 'selectMailbox', 'openThread', 'openComposeNew', 'window', onLoad)(CFG, { mailboxes: [] }, () => {}, () => {}, x.openComposeNew, window);
	return [x.page.closed, x.fields.mbx_to, x.fields.mbx_mode, x.state.draftDirty];
};
ok('a new message is open, to that address, and not a draft until something is written', JSON.stringify(opened({ composeTo: 'bob@far.example' })) === '[false,"bob@far.example","new",false]', opened({ composeTo: 'bob@far.example' }));
ok('and the address no longer names them, so a reload opens no second one', address === 'https://mail.example/profile/mailbox/mailbox?box=7', address);
ok('without one the mailbox opens as usual', opened({ composeTo: null })[0] === true, opened({ composeTo: null }));
c = compose();
const button = { addEventListener(name, fn) { this.click = fn; } };
new Function('$', 'openComposeNew', slice("var newMsgBtn = $('#mbx-new-message');", '// Compose: × is save-and-close'))(() => button, c.openComposeNew);
button.click({ type: 'click' });
ok('New message starts with no address', c.fields.mbx_to === '', c.fields.mbx_to);

console.log('== the line that says a message goes directly ==');
const speaks = ['ann@d.example', 'bob@d.example'];
const directLine = async (to, cc = '', bcc = '') => {
	const f = { mbx_to: { value: to }, mbx_cc: { value: cc }, mbx_bcc: { value: bcc } };
	const line = { hidden: false, textContent: 'Goes directly, from the compose before' };
	const asks = [];
	const post = async (url, body) => { asks.push(body.to); await line.wait;
		return { addresses: Object.fromEntries(body.to.split(', ').map(a => [a, speaks.includes(a)])) }; };
	const run = new Function('document', 'CFG', 'joineryApi', 'composeAliasId', 'setTimeout', 'clearTimeout',
		slice('var directHintTimer = null;', '// ---- compose attachments') + '; return refreshDirectHint;')(
		{ getElementById: id => id === 'mbx-direct-hint' ? line : f[id] }, { directStatusUrl: 'direct' }, { post }, () => 7, () => 0, () => {});
	run(); await settle();
	return { line, asks, f, run, shown: () => line.hidden ? '' : line.textContent };
};
const goes = 'Goes directly — no third party in the middle.';
ok('to one person who has it, it says so', (await directLine('ann@d.example')).shown() === goes);
ok('to one who has not, nothing', (await directLine('cat@x.example')).shown() === '');
ok('to two who both have it, nothing: it goes to both as ordinary email', (await directLine('ann@d.example, bob@d.example')).shown() === '');
ok('to one of two, nothing', (await directLine('ann@d.example, cat@x.example')).shown() === '');
ok('with a Cc, nothing', (await directLine('ann@d.example', 'cat@x.example')).shown() === '');
ok('with a Bcc, nothing', (await directLine('ann@d.example', '', 'cat@x.example')).shown() === '');
let d = await directLine('ann@d.example'), answered;
d.line.wait = new Promise(done => { answered = done; });
d.run(); d.f.mbx_cc.value = 'cat@x.example'; d.run();
answered(); await settle();
ok('an answer that comes after a Cc was written shows nothing', d.shown() === '', d.shown());
const heard = [];
new Function('document', 'queueDirectHint', 'markDraftDirty', slice('// Autosave: any edit to a compose field', 'var aliasSel = document'))(
	{ getElementById: id => ({ addEventListener: (name, fn) => heard.push([id, name, fn]) }) }, 'hint', 'dirty');
ok('it looks again when To, Cc or Bcc changes', heard.filter(h => h[2] === 'hint').map(h => h[0] + ' ' + h[1]).join() === 'mbx_to input,mbx_cc input,mbx_bcc input', heard);
let again = 0;
new Function('document', 'queueDirectHint', slice('function setCc(value) {', '\n\t}\n') + '\n}; setCc("");')({ getElementById: () => null }, () => { again++; });
ok('and when a compose is opened', again === 1, again);

console.log('RESULT: ' + (failed ? 'FAIL ' : 'PASS ') + passed + ' ' + failed);
process.exit(failed ? 1 : 0);
