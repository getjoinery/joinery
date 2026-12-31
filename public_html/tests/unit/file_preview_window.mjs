/**
 * The file preview window (assets/js/file-preview.js): what it shows for each
 * kind of file, what it says when a file gives no words, what happens at a shut
 * vault, and that nothing it read outlives it.
 *
 * @version 1.0
 */
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import { miniDom, gate } from '../lib/mini_dom.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.join(here, '../..');
const { check, finish, settle } = gate();

const { window, document, Event } = miniDom('https://site.test/drive');
Object.assign(document, { addEventListener: document.addEventListener.bind(document) });

// What the page around it provides, each recording what was asked of it.
const asked = [];
const answers = { fetch: [], text: [], unlock: true };
const urls = { made: 0, dropped: 0 };
const pdf = { views: 0, docs: 0, open: null };
const reply = (status, type, body) => ({ status, ok: status < 400, headers: { get: () => type }, blob: async () => new Blob([body || 'x'], { type }) });

window.JoineryVaultLock = { unlock: async () => { asked.push('unlock'); return answers.unlock; } };
window.JoineryDocText = { kindFor: (type, name) => (/\.(docx|txt)$/i.test(name) ? 'text' : null) };
window.JoineryPdfPages = { open: async (bytes) => (pdf.open || (async () => ({
	count: 2,
	mount: async () => { pdf.views++; return { redraw() {}, destroy() { pdf.views--; } }; },
	text: async () => ({ text: 'words of the pages', truncated: false }),
	destroy() { pdf.docs--; },
})))(bytes).then((d) => { pdf.docs++; return d; }) };
const joineryApi = { post: async (action, payload) => { asked.push(action + ' ' + payload.file_id); return answers.text.shift(); } };
let fetchedHow = null;
const fetchStub = async (url, how) => { asked.push('fetch ' + url); fetchedHow = how; return answers.fetch.shift(); };
const URLStub = { createObjectURL: () => { urls.made++; return 'blob:1'; }, revokeObjectURL: () => { urls.dropped++; } };

const source = fs.readFileSync(process.argv[2] || path.join(root, 'assets/js/file-preview.js'), 'utf8');
new Function('window', 'document', 'navigator', 'fetch', 'URL', 'joineryApi', 'JoineryVaultLock', 'JoineryDocText', 'JoineryPdfPages', source)(
	window, document, {}, fetchStub, URLStub, joineryApi, window.JoineryVaultLock, window.JoineryDocText, window.JoineryPdfPages);
const P = window.JoineryFilePreview;

const win = () => document.querySelector('dialog.jy-fp');
const note = () => win().querySelector('.jy-fp-note').textContent;
const words = () => win().querySelector('.jy-fp-text');
const button = (label) => win().querySelectorAll('button').find((b) => b.textContent === label);
const file = (over) => P.serverFile(Object.assign({ id: 7, name: 'notes.txt', size: 2048, kind: 'text', url: '/uploads/7' }, over));
const ok = (text, over) => Object.assign({ previewable: true, status: 'ok', category: 'docx', text, truncated: false, size_bytes: 2048 }, over);

// ---- what a file opened in this browser can be shown as
check(P.kindFor('application/octet-stream', 'Scan.PDF') === 'pdf', 'a PDF is known by its name');
check(P.kindFor('image/jpeg; charset=binary', 'x') === 'image' && P.kindFor('', 'a.webp') === 'image', 'a picture by its type or its name');
check(P.kindFor('image/svg+xml', 'logo.svg') === null, 'an SVG is never a picture');
check(P.kindFor('', 'vault.kdbx') === null, 'what cannot be shown has no kind');

// ---- words
answers.text = [ok('<b>Dear</b> Sam')];
P.open(file());
await settle();
check(words().textContent === '<b>Dear</b> Sam' && words().children.length === 0 && !words().hidden, 'a document\'s words are written as text, never as markup');
check(note() === 'Text only. Nothing in this file is opened or run. 2 KB.', 'and the window says so', note());
button('Close').click();
check(!win(), 'Close takes the window away');

for (const [status, says] of [['empty', 'no words'], ['secured', 'password-protected'], ['too_large', 'too large'], ['failed', 'could not be read'], ['something new', 'could not be read']]) {
	answers.text = [{ previewable: true, status, text: '', size_bytes: 1 }];
	P.open(file());
	await settle();
	check(note().includes(says) && words().hidden && button('Copy').disabled, 'status ' + status + ' has its own sentence and shows no words', note());
	button('Close').click();
}

// ---- a shut vault
asked.length = 0;
answers.text = [{ content_locked: true }, ok('sealed words')];
P.open(file({ sealed: true }));
await settle();
check(asked.join(', ') === 'file_text 7, unlock, file_text 7' && words().textContent === 'sealed words', 'words behind a shut vault: unlock, then ask again', asked);
document.dispatchEvent(new Event('joinery:vault-locked'));
check(!win(), 'and the window closes when the vault locks');

answers.unlock = false;
answers.text = [{ content_locked: true }];
P.open(file({ sealed: true }));
await settle();
check(note() === 'Your vault is locked, so this file stays closed.' && words().hidden, 'an unlock that is refused shows nothing', note());
button('Close').click();
answers.unlock = true;

asked.length = 0;
answers.fetch = [reply(423, 'text/html'), reply(200, 'application/octet-stream')];
P.open(file({ name: 'a.png', kind: 'image', sealed: true }));
await settle();
check(asked.join(', ') === 'fetch /uploads/7, unlock, fetch /uploads/7' && urls.made === 1, 'a picture behind a shut vault: the same', asked);
check(fetchedHow.cache === 'no-store', 'its bytes are fetched for the window alone', fetchedHow);
win().querySelector('img').onload();
check(!win().querySelector('img').hidden && !button('Copy'), 'the picture shows, with no Copy');
button('Close').click();
check(urls.dropped === 1, 'and its bytes are let go with the window');

answers.fetch = [reply(200, 'text/html; charset=utf-8')];
P.open(file({ name: 'a.png', kind: 'image' }));
await settle();
check(note() === 'This file could not be fetched.', 'a refusal that comes as a page is not taken for the file', note());
button('Close').click();

// ---- a PDF
answers.fetch = [reply(200, 'application/pdf')];
P.open(file({ name: 'a.pdf', kind: 'pdf' }));
await settle();
check(pdf.views === 1 && note().startsWith('2 pages, drawn as pictures.') && button('Copy').disabled, 'a PDF opens on its pages', note());
button('Show text').click();
await settle();
check(words().textContent === 'words of the pages' && !words().hidden && !button('Copy').disabled && !!button('Show pages'), 'Show text gives its words');
button('Show pages').click();
check(words().hidden && !!button('Show text'), 'and back');
button('Close').click();
check(pdf.views === 0 && pdf.docs === 0, 'closing lets the PDF go');

let arrive;
pdf.open = () => new Promise((r) => { arrive = r; });
answers.fetch = [reply(200, 'application/pdf')];
P.open(file({ name: 'a.pdf', kind: 'pdf' }));
await settle();
button('Close').click();
let late = 0;
arrive({ count: 1, mount: async () => { late = 99; }, text: async () => ({}), destroy() { late++; pdf.docs--; } });
await settle();
check(late === 1, 'a PDF that opens after the window closed is let go, not drawn', late);

pdf.open = async () => { const e = new Error('no'); e.name = 'PasswordException'; throw e; };
answers.fetch = [reply(200, 'application/pdf')];
P.open(file({ name: 'a.pdf', kind: 'pdf' }));
await settle();
check(note().includes('password-protected') && button('Show text').disabled, 'a protected PDF says so', note());
button('Close').click();

// ---- the buttons
let closes = 0;
answers.text = [ok('x')];
P.open(Object.assign(file({ edit: { label: 'Open in editor', url: '/edit?file=7' } }), { onClose: () => { closes++; } }));
await settle();
button('Open in editor').click();
check(window.location.href === '/edit?file=7', 'the edit button goes to the editor');
win().dispatchEvent(new Event('click'));
check(!win() && closes === 1, 'a click beside the window closes it, once told', closes);

answers.text = [ok('from the eye')];
const eye = document.createElement('button');
eye.setAttribute('data-jy-preview', JSON.stringify({ id: 9, name: 'b.txt', size: 1, kind: 'text', url: '/uploads/9' }));
document.body.appendChild(eye);
asked.length = 0;
eye.click();
await settle();
check(asked.join() === 'file_text 9' && words().textContent === 'from the eye', 'a button the server drew opens its own file', asked);
button('Close').click();

// ---- the mail reader under it
const reader = fs.readFileSync(path.join(root, 'plugins/mailbox/assets/mailbox_reader.js'), 'utf8');
check(reader.includes("document.querySelector('.mbx-modal-overlay, dialog[open]')) return;"),
	'Escape in an open dialog leaves the mail reader\'s message where it is');

finish();
