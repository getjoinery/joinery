/**
 * A message that did not reach the other site says so, and offers an email
 * instead as a link: to that person, only for a member who can write mail here
 * (the peer's email_url), and never where nothing may leave unsealed.
 *
 * paintTick() is sliced out of messenger.js by its markers; a slice that no
 * longer resolves is a failure.
 *
 * @version 1.0
 */
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import { miniDom, gate } from '../../../tests/lib/mini_dom.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const source = fs.readFileSync(process.argv[2] || path.join(here, '../assets/js/messenger.js'), 'utf8');
const { check, finish } = gate();

function slice(start, end) {
	const from = source.indexOf(start);
	const to = source.indexOf(end, from);
	check(from >= 0 && to > from, 'messenger.js still has ' + start);
	return source.slice(from, to);
}

const { document, el } = miniDom('https://site.test/profile/messenger');
const draw = new Function('document', 'state', 'conversationById', 'ICONS', slice('function node(', '\n\t}\n') + '\n\t}\n'
	+ slice('function paintTick(', 'function actionButton(') + '; return paintTick;');

/** The mark on a message in this conversation: what it says, and where its link goes. */
function mark(conversation, state = 'failed') {
	const meta = el('div', {}, [el('span', {}, ['10:00'])]);
	document.body.appendChild(meta);
	draw(document, { openId: 5 }, (id) => (id === 5 ? conversation : null), { check: '', warn: '', clock: '' })(meta, { is_mine: true, delivery_state: state });
	const tick = meta.querySelector('.msgr-tick');
	const link = tick.querySelector('a');
	return [tick.textContent, link ? link.href : null];
}
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const peer = (url) => [{ address: 'ann@far.example', name: 'Ann', email_url: url }];
const url = '/profile/mailbox/mailbox?compose=ann%40far.example';

let said = mark({ remote_peers: peer(url), sealed_exits_only: false });
check(same(said, ['Not delivered to the other site. Send an email instead', url]), 'a failed message links to a new mail to that person', said);
said = mark({ remote_peers: peer(null), sealed_exits_only: false });
check(same(said, ['Not delivered to the other site.', null]), 'a member with no mailbox here is offered none', said);
said = mark({ remote_peers: peer(url), sealed_exits_only: true });
check(same(said, ['Not delivered to the other site.', null]), 'nor is one where nothing may leave unsealed', said);
said = mark(null);
check(same(said, ['Not delivered to the other site.', null]), 'a conversation not in the list says it alone', said);
said = mark({ remote_peers: peer(url), sealed_exits_only: false }, 'delivered');
check(said[1] === null, 'a delivered message has no link', said);
finish();
