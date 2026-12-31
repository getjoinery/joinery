/**
 * The text editor window (assets/js/text-editor.js): what a save changes in a
 * file, what it refuses to overwrite, what happens to unsaved text when the
 * vault locks or the window is left, and that a Fortress file's text goes out
 * sealed or not at all.
 *
 * @version 1.0
 */
import fs from 'fs';
import path from 'path';
import { createHash } from 'crypto';
import { fileURLToPath } from 'url';
import { miniDom, gate } from '../lib/mini_dom.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const { check, finish, settle } = gate();
const { window, document, el, Event } = miniDom('https://site.test/drive');

// ---- the page around it

const templates = {
	markdown: () => el('div', { class: 'jy-ed', 'data-jy-editor': 'markdown' }, [
		el('button', { 'data-jy-ed-view': 'write' }), el('button', { 'data-jy-ed-view': 'split' }), el('button', { 'data-jy-ed-view': 'preview' }),
		el('button', { 'data-jy-ed-action': 'bold' }), el('button', { 'data-jy-ed-action': 'fullscreen' }),
		el('textarea'), el('div', { class: 'jy-ed-preview' })]),
	text: () => el('textarea'),
};
for (const name of Object.keys(templates)) {
	const t = el('template', { id: 'jy-text-editor-' + name });
	t.content = name;
	document.body.appendChild(t);
}
document.importNode = (name) => templates[name]();

const sha = (bytes) => createHash('sha256').update(bytes).digest('hex');
const bytesOf = (text) => Buffer.from(text, 'utf8');
const vault = { open: true, asked: 0, gives: true };
const refusal = (message, reason) => Object.assign(new Error(message), { data: { reason } });

// One file, as the server holds it.
const server = { file: null, sends: [], lose: false, meanwhile: null, fetches: 0 };
function put(text, over) {
	server.file = Object.assign({ id: 7, name: 'notes.txt', bytes: Buffer.isBuffer(text) ? text : bytesOf(text), level: 'standard', change: 1, meta: 'm1' }, over);
	Object.assign(server, { sends: [], lose: false, meanwhile: null });
	Object.assign(vault, { open: true, asked: 0, gives: true });
}
const entry = () => {
	const f = server.file;
	const own = f.level === 'standard' || f.hashed ? sha(f.bytes) : null;
	return { id: f.id, name: f.name, mime: 'text/plain', size: f.bytes.length, encrypted: f.level === 'fortress', protection_level: f.level,
		content_sha256: own, head_change_id: f.change, encrypted_metadata: f.meta, download_url: '/uploads/7', deleted: !!f.deleted };
};
const joineryApi = { post: async (action) => {
	if (action !== 'drive_stat') throw new Error('unexpected ' + action);
	return { items: server.file ? [entry()] : [] };
} };
const fetchStub = async () => {
	server.fetches++;
	if (server.file.level === 'private' && !vault.open) return { status: 423, ok: false };
	const bytes = server.cut ? server.file.bytes.subarray(1) : server.file.bytes;
	return { status: 200, ok: true, blob: async () => new Blob([bytes]) };
};
const JoineryDriveUpload = {
	sha256Hex: async (blob) => sha(Buffer.from(await blob.arrayBuffer())),
	send: async (body, init, complete) => {
		const f = server.file;
		const sent = Buffer.from(await body.arrayBuffer());
		server.sends.push({ sent, init, complete });
		if (f.level === 'private' && !vault.open) throw refusal('Your vault is locked.', 'vault_needed');
		if (server.meanwhile) { const m = server.meanwhile; server.meanwhile = null; m(); }
		if (init.base_sha256 && entry().content_sha256 && init.base_sha256 !== entry().content_sha256) throw refusal('Changed.', 'head_moved');
		if (complete.base_metadata_sha256 && complete.base_metadata_sha256 !== 'hash of ' + f.meta) throw refusal('Renamed.', 'moved_since');
		f.bytes = sent;
		f.change++;
		if (server.lose) { server.lose = false; throw new Error('The connection was lost.'); }
		return { file: entry() };
	},
};
const JoineryVaultLock = { unlock: async () => { vault.asked++; vault.open = vault.gives; return vault.gives; } };
const asks = { said: [], answer: false };
const JoineryModal = { confirmAsync: async (message) => { asks.said.push(message); return asks.answer; } };
const told = (message) => Object.assign(new Error(message), { told: true });
Object.assign(window, { JoineryVaultLock, JoineryFilePreview: { told }, joineryPageData: () => ({ maxBytes: 1000 }) });

const source = fs.readFileSync(process.argv[2] || path.join(here, '../../assets/js/text-editor.js'), 'utf8');
new Function('window', 'document', 'fetch', 'joineryApi', 'JoineryDriveUpload', 'JoineryVaultLock', 'JoineryModal', 'joineryPageData', source)(
	window, document, fetchStub, joineryApi, JoineryDriveUpload, JoineryVaultLock, JoineryModal, window.joineryPageData);
const T = window.JoineryTextEditor;

const win = () => document.querySelector('dialog.jy-te');
const box = () => win().querySelector('textarea');
const note = () => win().querySelector('.jy-fp-note').textContent;
const button = (label) => win().querySelectorAll('.jy-fp-actions button').find((b) => b.textContent === label && !b.hidden);
const press = async (label) => { button(label).click(); await settle(); };
const type = (text) => { box().value = text; box().dispatchEvent(new Event('input')); };
const now = () => server.file.bytes.toString('utf8');
const closes = [];
const start = async (over) => {
	closes.length = 0;
	T.open(Object.assign({ id: 7, name: 'notes.txt', editor: 'text', onClose: (saved) => closes.push(saved) }, over));
	await settle();
};
const leaveWindow = async () => { asks.answer = true; win().dispatchEvent(new Event('cancel', { bubbles: false, cancelable: true })); await settle(); asks.answer = false; asks.said.length = 0; };

// ---- the bytes: only what was typed changes
const back = (bytes, change) => { const d = T.read(new Uint8Array(bytes)); return Buffer.from(T.write(d, change ? change(d.text) : d.text)); };
for (const [name, text] of [['unix', 'a\nb\n'], ['windows', 'a\r\nb\r\n'], ['old mac', 'a\rb'], ['mixed', 'a\r\nb\nc\rd\r\n\r\n'], ['no last line end', 'a\nb'],
	['empty', ''], ['one line end', '\r\n'], ['a byte-order mark', '\uFEFFa\r\nb'], ['wide characters', 'Grüße 👋\r\n漢字'], ['two marks', '\uFEFF\uFEFFa']]) {
	check(back(bytesOf(text)).equals(bytesOf(text)), 'untouched, a file comes back byte for byte: ' + name);
}
check(!T.read(bytesOf('a\r\nb\rc')).text.includes('\r'), 'the box is given \\n for every line end, as it would give them back');
const mixed = 'one\r\ntwo\r\nthree\nfour\r\n';
check(back(bytesOf(mixed), (t) => t.replace('two', 'TWO')).toString() === 'one\r\nTWO\r\nthree\nfour\r\n', 'a changed line leaves the others\' ends alone');
check(back(bytesOf(mixed), (t) => t.replace('one\n', 'one\nnew\n')).toString() === 'one\r\nnew\r\ntwo\r\nthree\nfour\r\n', 'a new line gets the end the file uses most');
check(back(bytesOf(mixed), (t) => t.replace('two\n', '')).toString() === 'one\r\nthree\nfour\r\n', 'a removed line takes its own end with it');
check(back(bytesOf('a\r\nb'), (t) => t + '\nc').toString() === 'a\r\nb\r\nc', 'the last line gets one when another follows');
for (const [name, bytes] of [['not UTF-8', [72, 0xff, 0xfe]], ['a zero byte', [72, 0, 72]]]) {
	let said = null;
	try { T.read(new Uint8Array(bytes)); } catch (e) { said = e; }
	check(said && said.told && /Download it/.test(said.message), name + ' is refused, in words', said && said.message);
}

// ---- open, change, save
put('<script>x</script>\r\nb\r\n');
await start({ name: 'page.html' });
check(box().value === '<script>x</script>\nb\n' && !win().querySelector('script'), 'a page opens as its text');
check(box().getAttribute('wrap') === 'off' && box().spellcheck === false, 'code is not wrapped or spell-checked');
check(button('Close') && button('Save').disabled, 'with nothing changed there is nothing to save or cancel');
type('<script>y</script>\nb\n');
check(button('Cancel') && !button('Save').disabled, 'a change offers Save and Cancel');
await press('Save');
check(now() === '<script>y</script>\r\nb\r\n', 'the save is the file with that change', now());
check(server.sends.length === 1 && server.sends[0].init.file_id === 7 && server.sends[0].init.base_sha256 === sha(bytesOf('<script>x</script>\r\nb\r\n'))
	&& server.sends[0].complete.base_sha256 === server.sends[0].init.base_sha256, 'a new version of this file, naming what it was based on at both steps');
check(!win() && closes.length === 1 && closes[0] === true, 'and Save closes the window, saying something was saved', closes);

put('a');
await start();
check(box().spellcheck === true && !box().hasAttribute('wrap'), 'a note is wrapped and spell-checked');
type('ab');
const key = box().press('s', { ctrlKey: true });
await settle();
check(key.defaultPrevented && now() === 'ab' && win() && note() === 'Saved.' && button('Close'), 'Ctrl+S saves and stays');
type('abc');
await press('Save');
check(now() === 'abc' && !win(), 'and the next save is based on that one');

// ---- what cannot be opened
for (const [name, say, over] of [['in the trash', 'in the trash', { deleted: true }], ['too large', 'too large', {}], ['Fortress by now', 'Open this file from Drive', { level: 'fortress' }]]) {
	put(name === 'too large' ? 'x'.repeat(1001) : 'x', over);
	await start();
	check(note().includes(say) && win().querySelector('.jy-te-field').hidden && button('Save').disabled, 'a file ' + name + ' is not opened, and says why', note());
	await press('Close');
}
put('a');
server.file = null;
await start();
check(note().includes('no longer here'), 'nor one that is gone', note());
await press('Close');
put('whole');
server.cut = true; server.fetches = 0;
await start();
check(note().includes('not the whole file') && server.fetches === 2, 'nor one that came back cut short, twice over', note());
server.cut = false;
await press('Close');

// ---- someone else's change
put('base');
await start();
type('mine');
server.file.bytes = bytesOf('theirs');
await press('Save');
check(now() === 'theirs' && server.sends.length === 0 && box().value === 'mine', 'a file changed meanwhile is not overwritten, and nothing is sent');
check(note().includes('changed somewhere else') && !button('Save') && button('Save mine anyway'), 'the window says so, and the button says what it would do', note());
server.file.bytes = bytesOf('theirs again');
server.meanwhile = () => { server.file.bytes = bytesOf('third'); };
await press('Save mine anyway');
check(now() === 'third' && win(), 'even then, a change that lands while it is on its way is not overwritten');
await press('Save mine anyway');
check(now() === 'mine' && !win(), 'and pressed with nothing in between, it is saved');

put('base');
await start();
type('mine');
server.meanwhile = () => { server.file.bytes = bytesOf('raced'); };
await press('Save');
check(now() === 'raced' && button('Save mine anyway'), 'a change that lands during the save is refused by the server, and shown the same way');
await leaveWindow();

put('base');
await start();
type('mine');
server.lose = true;
await press('Save');
check(now() === 'mine' && note().includes('connection was lost') && note().includes('still here'), 'a lost answer keeps the text', note());
await press('Save');
check(!win() && now() === 'mine', 'and its save is known as this window\'s own, not somebody else\'s');

// ---- leaving
put('a');
await start();
win().dispatchEvent(new Event('cancel', { bubbles: false, cancelable: true }));
await settle();
check(!win() && asks.said.length === 0 && closes[0] === false, 'with nothing changed, Escape closes it without a question');
await start();
type('ab');
win().dispatchEvent(new Event('cancel', { bubbles: false, cancelable: true }));
await settle();
check(win() && asks.said.length === 1 && box().value === 'ab', 'unsaved, Escape asks, and Keep editing keeps it');
const again = new Event('cancel', { bubbles: false, cancelable: false });
win().dispatchEvent(again);
check(!again.defaultPrevented && asks.said.length === 1, 'an Escape the browser will not have stopped asks nothing yet');
win().close();
win().dispatchEvent(new Event('close', { bubbles: false }));
check(win().open, 'the window it closed is put back');
await settle();
check(asks.said.length === 2 && box().value === 'ab', 'and then asks');
let unload = new Event('beforeunload', { bubbles: false });
window.dispatchEvent(unload);
check(unload.defaultPrevented, 'the browser asks before the page goes');
asks.answer = true;
await press('Cancel');
check(!win() && now() === 'a' && closes[0] === false, 'Cancel, confirmed, saves nothing');
asks.answer = false;
unload = new Event('beforeunload', { bubbles: false });
window.dispatchEvent(unload);
check(!unload.defaultPrevented, 'and the page is free to go again');

// ---- a Private file
put('sealed words', { level: 'private', hashed: true });
vault.open = false;
await start({ sealed: true });
check(vault.asked === 1 && box().value === 'sealed words', 'a shut vault is asked for, and then the file opens');
document.dispatchEvent(new Event('joinery:vault-locked'));
check(!win(), 'unchanged, it closes when the vault locks');

vault.open = true;
await start({ sealed: true, editor: 'markdown', name: 'notes.md' });
type('sealed words, more');
win().querySelector('.jy-ed-preview').textContent = 'sealed words, drawn';
vault.open = false;
document.dispatchEvent(new Event('joinery:vault-locked'));
check(box().value === '' && !win().textContent.includes('sealed words') && win().querySelector('.jy-te-field').hidden, 'changed, its words leave the page');
check(button('Unlock') && button('Discard') && !button('Save') && note().includes('unsaved changes are kept'), 'and the window offers to unlock or discard', note());
vault.gives = false;
await press('Unlock');
check(box().value === '' && button('Unlock'), 'an unlock that is refused shows nothing');
vault.gives = true;
await press('Unlock');
check(box().value === 'sealed words, more' && button('Save') && !button('Unlock'), 'unlocked, they are back, still to be saved');
vault.open = false; vault.asked = 0;
await press('Save');
check(vault.asked === 1 && now() === 'sealed words, more' && !win(), 'a save the vault refuses asks for it once, and goes through');

put('no hash kept', { level: 'private' });
await start({ sealed: true });
type('mine');
server.file.bytes = bytesOf('theirs'); server.file.change++;
await press('Save');
check(now() === 'theirs' && button('Save mine anyway'), 'where no hash is recorded, a change is known by its place in the change feed');
await leaveWindow();

// ---- a Fortress file
const mask = (bytes) => Buffer.from(bytes.map((b) => b ^ 0x55));
const device = {
	scope: 'drive', unlock: async () => { vault.asked++; if (!vault.gives) throw new Error('cancelled'); },
	open: async () => new Uint8Array(mask(server.file.bytes)),
	seal: async (item, blob) => ({ body: new Blob([mask(Buffer.from(await blob.arrayBuffer()))]),
		complete: { encrypted_metadata: 'sealed name', base_metadata_sha256: 'hash of ' + item.encrypted_metadata } }),
};
const fortress = { device, editor: 'markdown', name: 'diary.md' };
put(mask(bytesOf('# secret\r\n')), { level: 'fortress', hashed: true });
await start(fortress);
check(box().value === '# secret\n' && box().spellcheck === false, 'a Fortress file opens in this browser, with no spelling service');
check(win().querySelectorAll('[data-jy-ed-view]').length === 0 && win().querySelectorAll('[data-jy-ed-action]').length === 1, 'its Markdown has no preview, which the server would draw');
type('# secret plan\n');
server.meanwhile = () => { server.file.meta = 'm2'; };
await press('Save');
check(!win() && mask(server.file.bytes).toString() === '# secret plan\r\n', 'its save lands, and a rename meanwhile is sealed under again');
check(server.sends.length === 2 && server.sends[1].complete.base_metadata_sha256 === 'hash of m2' && server.sends[1].init.base_metadata_sha256 === 'hash of m2', 'naming the metadata it replaces');
check(!server.sends.some((s) => (s.sent.toString() + JSON.stringify(s.init) + JSON.stringify(s.complete)).match(/secret plan|diary/)), 'and neither its words nor its name were sent readable');

put(mask(bytesOf('one')), { level: 'fortress', hashed: true });
await start(fortress);
type('two');
document.dispatchEvent(new Event('joinery:vault-scope-locked', { detail: { scope: 'mail' } }));
check(box().value === 'two', 'another scope\'s lock leaves it alone');
document.dispatchEvent(new Event('joinery:vault-scope-locked', { detail: { scope: 'drive' } }));
check(box().value === '' && button('Unlock'), 'its own takes the words off the page');
await press('Unlock');
check(box().value === 'two', 'and unlocking brings them back');
const was = server.file.bytes;
server.file.level = 'standard';
await press('Save');
// Its content is the same, so this is the level alone.
check(server.sends.length === 0 && server.file.bytes === was && note().includes('not end-to-end encrypted any more'), 'a file the server can read by now is sent nothing', note());
await leaveWindow();
put('plain');
await start();
type('plainer');
server.file.level = 'fortress'; server.file.hashed = true;
await press('Save');
check(server.sends.length === 0 && note().includes('end-to-end encrypted now'), 'nor is readable text sent into a file that is Fortress by now', note());
await leaveWindow();

// ---- a button on a server-drawn page
put('a');
document.body.appendChild(el('button', { id: 'pencil', 'data-jy-text-edit': JSON.stringify({ id: 7, name: 'notes.md', editor: 'markdown', sealed: false }) }));
document.getElementById('pencil').click();
await settle();
check(win() && win().querySelectorAll('[data-jy-ed-view]').length === 3 && win().querySelector('.jy-ed').getAttribute('data-jy-ed-own-images') === '1',
	'the page\'s pencil opens it, Markdown with its preview, which loads no other site\'s pictures');
check(!win().querySelector('[data-jy-ed-action="fullscreen"]'), 'and no full-screen button that would leave the window');
await press('Close');
check(window.location.reloads === 0, 'closed unchanged, the page stays as it is');
document.getElementById('pencil').click();
await settle();
type('b');
await press('Save');
check(window.location.reloads === 1, 'after a save it is drawn again');

finish();
