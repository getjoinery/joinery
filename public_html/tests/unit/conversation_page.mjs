/**
 * assets/js/conversation-page.js under Node: sending a message once, and what
 * is typed while it goes. The page and the site's answers are stand-ins.
 *
 * @version 1.0
 */
import fs from 'fs';
import vm from 'vm';
import path from 'path';
import { fileURLToPath } from 'url';
import { miniDom, gate } from '../lib/mini_dom.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const src = fs.readFileSync(process.argv[2] || path.join(here, '../../assets/js/conversation-page.js'), 'utf8');
const { check, settle, finish } = gate();

/** The page open on a conversation, or on a first message with none yet. */
function open(config) {
	const { window, document, el, Event } = miniDom('https://site.test/profile/conversation');
	const box = el('textarea', { id: 'message-input' });
	const send = el('button', { type: 'button', id: 'send-btn' }, ['Send']);
	const list = el('div', { id: 'conversation-messages' });
	document.body.appendChild(list);
	document.body.appendChild(box);
	document.body.appendChild(send);
	const sent = [], waiting = [], told = [];
	const joineryApi = { post(action, body) { sent.push(body.body); return new Promise((ok, no) => waiting.push({ ok, no })); } };
	const joineryPageData = () => config;
	window.joineryPageData = joineryPageData;
	vm.runInNewContext(src, { window, document, joineryApi, joineryPageData, alert: (m) => told.push(m), confirm: () => true, console });
	document.dispatchEvent(new Event('DOMContentLoaded'));
	return { window, box, send, list, sent, waiting, told };
}
const answer = (body, id) => ({ body, sent_time: '2026-01-02 03:04:05', conversation_id: id });

let p = open({ conversation_id: 7 });
p.box.type('First');
p.box.press('Enter');
p.box.press('Enter');
check(p.sent.length === 1, 'Enter twice sends the message once', p.sent);
p.box.type('Second');
p.box.press('Enter');
check(p.sent.length === 1, 'the next message waits for the one that is going', p.sent);
p.waiting.shift().ok(answer('First'));
await settle();
check(p.list.children.length === 1, 'the message is in the thread, once', p.list.children.length);
check(p.box.value === 'Second' && !p.send.disabled, 'what was typed meanwhile is still in the box', p.box.value);
p.box.press('Enter');
check(p.sent.join('|') === 'First|Second' && p.box.value === '', 'and is sent next', p.sent);

p.box.type('Third');
p.waiting.shift().no(new Error('No connection.'));
await settle();
check(p.box.value === 'Second\nThird' && p.told[0] === 'No connection.' && !p.send.disabled, 'a message that did not go is back in the box, before what was typed since', [p.box.value, p.told]);

p = open({ compose: true, recipient_id: 9 });
p.box.type('Hello');
p.send.click();
p.send.click();
p.box.type(' again');
check(p.sent.length === 1 && p.box.value === 'Hello', 'a first message holds the box: its answer opens another page', [p.sent, p.box.value]);
p.waiting.shift().no(new Error('No connection.'));
await settle();
p.box.type(' there');
check(p.box.value === 'Hello there' && !p.send.disabled, 'which is free again when it did not go', p.box.value);
p.send.click();
p.waiting.shift().ok(answer('Hello there', 12));
await settle();
check(p.window.location.href === '/profile/conversation?id=12', 'and when it goes, its conversation opens', p.window.location.href);
finish();
