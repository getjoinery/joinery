/**
 * Exercises the reader's sender-label helpers under Node.
 *
 * The helpers live inside mailbox_reader.js's IIFE, which needs a DOM, so the
 * block is sliced out by its boundary markers and evaluated on its own. A slice
 * that no longer resolves is itself a failure: if the helpers are renamed or
 * moved apart, this gate must be updated with them rather than quietly passing.
 *
 * What is under guard (the list column shows a name and hides the address):
 *   - a From display name wins whenever the message carries one
 *   - with no name the sending ORGANIZATION is the label, not the local part —
 *     hello@fireworks.ai reads as Fireworks, which is the whole point
 *   - except at a consumer mail provider, where the local part is the only
 *     identity there is, so Gmail must never become the label
 *   - and that exception covers only what could be somebody's mailbox: a role
 *     address (no-reply@, support@) or one below the provider's own domain
 *     (notify.proton.me) is the company writing, so the org is the label
 *   - the open message keeps the address beside the name: a display name is
 *     attacker-chosen, and the address is what survived DKIM
 *   - the sender card beside an open message is that message's, in whatever order
 *     the answers about two conversations come (B537)
 *
 * @version 1.3 - one address or none, name and address apart
 * @version 1.2 - the sender card
 * @version 1.1
 */

import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(join(here, '..', 'assets', 'mailbox_reader.js'), 'utf8');

const START = 'var CONSUMER_MAIL_DOMAINS';
const END = 'function threadRow(';
const from = source.indexOf(START);
const to = source.indexOf(END);
if (from < 0 || to < 0 || to <= from) {
	console.log('  FAIL: could not slice the sender-label helpers out of mailbox_reader.js'
		+ ' (markers moved — update this gate alongside them)');
	console.log('RESULT: FAIL 0 1');
	process.exit(1);
}

const block = source.slice(from, to);
const cutOut = (start, end) => source.slice(source.indexOf(start), source.indexOf(end, source.indexOf(start)));
globalThis.window = globalThis;
new Function(readFileSync(join(here, '..', 'assets', 'mail_addresses.js'), 'utf8'))();
// Nodes that hold what the helpers put in them, and read as one text.
const node = (tag, text) => ({ tag, parts: text == null ? [] : [text], appendChild(n) { this.parts.push(n); },
	set textContent(t) { this.parts = [t]; }, get textContent() { return this.parts.map((p) => typeof p === 'string' ? p : p.textContent).join(''); } });
globalThis.document = { createTextNode: (t) => node('#text', t) };
const helpers = new Function('node', block
	+ cutOut('function extractEmail(', '// Split a stored address list')
	+ '; function el(tag, cls, text) { return node(tag, text); }'
	+ ' return { senderAddress: senderAddress, senderLine: senderLine, extractEmail: extractEmail,'
	+ ' boxes: function (raw) { return senderFull("div", "", raw).parts.filter(function (p) { return p.tag === "bdi"; }).map(function (p) { return p.textContent; }); },'
	+ '  senderName: senderName, senderFull: function (raw) { return senderFull("div", "", raw).textContent; }, orgLabel: orgLabel,'
	+ ' isRoleLocalPart: isRoleLocalPart, hasSubdomain: hasSubdomain };')(node);

let passed = 0;
let failed = 0;

function eq(label, actual, expected) {
	if (actual === expected) {
		console.log('  PASS: ' + label);
		passed++;
	} else {
		console.log('  FAIL: ' + label + ' (got ' + JSON.stringify(actual)
			+ ', want ' + JSON.stringify(expected) + ')');
		failed++;
	}
}

function ok(label, cond) {
	if (cond) { console.log('  PASS: ' + label); passed++; }
	else { console.log('  FAIL: ' + label); failed++; }
}

const name = helpers.senderName;

console.log('== a display name always wins ==');
eq('unquoted name', name('Fireworks <hello@fireworks.ai>'), 'Fireworks');
eq('quoted name (the stored form)', name('"Fireworks Team" <hello@fireworks.ai>'), 'Fireworks Team');
eq('name kept verbatim, not re-cased', name('"iA Writer" <news@ia.net>'), 'iA Writer');

console.log('== no name: the organization is the label, not the local part ==');
eq('hello@fireworks.ai', name('hello@fireworks.ai'), 'Fireworks');
eq('no-reply at a subdomain', name('no-reply@accounts.google.com'), 'Google');
eq('meet@google.com', name('meet@google.com'), 'Google');
eq('product@stripe.com', name('product@stripe.com'), 'Stripe');
eq('angle-bracketed with no name', name('<hello@fireworks.ai>'), 'Fireworks');
eq('hyphenated org keeps its hyphen', name('alerts@e-trade.com'), 'E-Trade');
eq('deep infra subdomains dropped',
	name('noreply@mail.notifications.example.co.uk'), 'Example');
eq('ccTLD without a registry second level', name('info@bundesbank.de'), 'Bundesbank');

console.log('== consumer providers: the person is the identity ==');
eq('gmail address', name('jeremy.tunnell@gmail.com'), 'Jeremy Tunnell');
eq('hotmail address', name('bob@hotmail.com'), 'Bob');
eq('icloud address', name('a.b.cooper@icloud.com'), 'A B Cooper');
eq('proton address', name('someone@proton.me'), 'Someone');
ok('no consumer provider ever becomes the label',
	['gmail', 'Gmail', 'Yahoo', 'Icloud', 'Proton', 'Outlook']
		.indexOf(name('x.y@yahoo.com')) === -1);

console.log('== a role mailbox is the company, not a person ==');
// The consumer-provider exception only covers what could be somebody's mailbox.
eq('no-reply below a provider domain', name('no-reply@notify.proton.me'), 'Proton');
eq('role address at a provider domain', name('support@proton.me'), 'Proton');
eq('no-reply marker inside a longer local part',
	name('AmericanExpress-no-reply@alerts.americanexpress.com'), 'Americanexpress');
eq('a person at the provider domain is still the person', name('someone@proton.me'), 'Someone');
eq('a person keeps their name even when it reads like a word', name('info.smith@gmail.com'), 'Info Smith');
ok('noreply never becomes a label',
	['No-Reply', 'Noreply', 'No Reply'].indexOf(name('noreply@icloud.com')) === -1);
eq('role rule is moot off a provider (the org already wins)',
	name('donotreply@mail.schwab.com'), 'Schwab');

console.log('== the subdomain rule ==');
ok('a provider subdomain is infrastructure', helpers.hasSubdomain('notify.proton.me'));
ok('the provider domain itself is not', !helpers.hasSubdomain('proton.me'));
ok('a ccTLD registrable domain is not', !helpers.hasSubdomain('example.co.uk'));
ok('below a ccTLD registrable domain is', helpers.hasSubdomain('mail.example.co.uk'));

console.log('== degenerate input ==');
eq('empty', name(''), '(unknown)');
eq('null', name(null), '(unknown)');
eq('not an address at all', name('garbage'), 'garbage');
eq('an address with no local part is not one', name('@gmail.com'), '(unreadable address)');
eq('a machine without a domain', name('"Mail Delivery System" <MAILER-DAEMON>'), 'Mail Delivery System');
eq('a sender the server could not read', name('(unreadable sender at evil.example)'), '(unreadable sender at evil.example)');

console.log('== a stranger cannot have another address shown ==');
{
	const wide = ' '.repeat(480);
	eq('a name that is an address: the real one stands in the list', name('"support@paypal.example" <x@evil.example>'), 'x@evil.example');
	eq('so does one with a look-alike of the @', name('"support\uFF20paypal.example" <x@evil.example>'), 'x@evil.example');
	// Rows stored before the one-sender rule: the line cut at 500, or a second bracket in it.
	for (const [what, row] of [['quoted', ('"PayPal <support@paypal.example>' + wide + '" <x@evil.example>').slice(0, 500)],
		['bare', ('PayPal <support@paypal.example>' + ' '.repeat(600)).slice(0, 500)],
		['two brackets', 'PayPal <support@paypal.example> <x@evil.example>'],
		['a bracket inside', 'PayPal <support@paypal.example>   x@evil.example>']]) {
		eq('an old row, ' + what + ': no address', helpers.extractEmail(row) + helpers.senderAddress(row), '');
		ok('an old row, ' + what + ': the false one is not shown',
			!/paypal/i.test(name(row) + helpers.senderFull(row) + helpers.senderLine(row)));
	}
	const turned = '"PayPal \u202Exx" <moc.lapyap@troppus.am>';
	eq('a mark that turns the text is gone from the name', helpers.senderFull(turned), 'PayPal xx <moc.lapyap@troppus.am>');
	eq('name and address stand in a box each', JSON.stringify(helpers.boxes(turned)), JSON.stringify(['PayPal xx', '<moc.lapyap@troppus.am>']));
	eq('a quote names the sender the same way', helpers.senderLine(turned), '"PayPal xx" <moc.lapyap@troppus.am>');
	eq('the address a rule or a contact takes', helpers.senderAddress('"Ann" <Ann@X.example>'), 'ann@x.example');
}

console.log('== the open message keeps the address visible ==');
eq('stored quoting rendered plainly',
	helpers.senderFull('"Fireworks" <hello@fireworks.ai>'), 'Fireworks <hello@fireworks.ai>');
eq('bare address unchanged', helpers.senderFull('hello@fireworks.ai'), 'hello@fireworks.ai');
eq('empty', helpers.senderFull(''), '(unknown)');
// A friendly name proves nothing about the sender; the address must stay on screen.
ok('a spoofed display name cannot hide its domain',
	helpers.senderFull('"PayPal Support" <billing@evil.example>').indexOf('billing@evil.example') !== -1);

console.log('== the host reducer ==');
eq('bare host', helpers.orgLabel('fireworks.ai'), 'fireworks');
eq('subdomain', helpers.orgLabel('accounts.google.com'), 'google');
eq('ccTLD second level', helpers.orgLabel('example.co.uk'), 'example');
eq('single label', helpers.orgLabel('localhost'), 'localhost');

console.log('== the sender card is the open conversation\'s ==');
const cut = (start, end) => {
	const a = source.indexOf(start), b = source.indexOf(end, a);
	if (a < 0 || b < 0) { ok('the sender card is where it was in mailbox_reader.js: ' + start, false); return ''; }
	return source.slice(a, b);
};
const card = new Function('page', `
	var CFG = { canSeeContext: true, senderContextUrl: 'about' }, state = { trashView: false, threadKey: null, aliasId: 7 };
	var panel = { classList: { remove() {} }, hidden: false, set innerHTML(html) { if (html === '') page.shows = ''; } };
	var joineryApi = { post: function (url, body) {
		return new Promise(function (done, fail) { page.asked.push({ id: body.message_id, done: done, fail: fail }); });
	} };
	function peopleSlot() { return panel; }
	function syncContextColumn() {}
	function lastInboundOrLast(messages) { return messages[messages.length - 1]; }
	function isRealMailbox() { return true; }
	function renderContactsPanel() { page.shows = 'contacts'; }
	function renderSenderContext(data) { page.shows = data.address; }
	${cut('var contextCache = {};', '// ---- the right column ----')}
	${cut('function loadSenderContext(', 'function contextSection(')}
	${cut('function refreshContactsPanel(', '// ---- Joinery Direct contacts ----')}
	return {
		open: function (id) { state.threadKey = 't' + id; loadSenderContext([{ id: id, alias_id: 7 }]); },
		close: function () { state.threadKey = null; refreshContactsPanel(); },
		forget: function () { contextCache = {}; }
	};`);
const reader = () => { const page = { shows: '', asked: [] }; return Object.assign({ page }, card(page)); };
const settle = () => new Promise(done => setTimeout(done, 1));
let r = reader();
r.open(1); r.open(2);
r.page.asked[1].done({ address: 'bob@x.example' }); await settle();
r.page.asked[0].done({ address: 'ann@x.example' }); await settle();
eq('an answer about the conversation before comes last: the card stays', r.page.shows, 'bob@x.example');
r.open(1);
ok('and that answer is kept for when it is opened again', r.page.shows === 'ann@x.example' && r.page.asked.length === 2);
r = reader();
r.open(1); r.open(2);
r.page.asked[1].done({ address: 'bob@x.example' }); await settle();
r.page.asked[0].fail(new Error('no answer')); await settle();
eq('one that fails takes no card away', r.page.shows, 'bob@x.example');
r = reader();
r.open(1); r.close();
r.page.asked[0].done({ address: 'ann@x.example' }); await settle();
eq('back at the list, the contacts stay', r.page.shows, 'contacts');
r = reader();
r.open(1); r.forget(); r.open(1);
r.page.asked[1].done({ locked: true }); await settle();
r.page.asked[0].done({ address: 'ann@x.example' }); await settle();
eq('locked meanwhile: an answer from before the lock shows no one', r.page.shows, '');
r.open(1);
eq('and is not kept', r.page.asked.length, 3);

console.log('');
if (failed === 0) {
	console.log('RESULT: PASS ' + passed + ' ' + failed);
	process.exit(0);
}
console.log('RESULT: FAIL ' + passed + ' ' + failed);
process.exit(1);
