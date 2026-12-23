/**
 * The heading of an open conversation, and the subject a reply starts from,
 * are the newest message's as just loaded, never the list row's it was opened
 * from: that row may have been drawn while the vault was locked ("Sealed
 * message"), or while it was open.
 *
 * The helpers are sliced out of mailbox_reader.js by their markers; a slice
 * that no longer resolves is a failure (see sender_name.mjs).
 *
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

const h = new Function('var state = { threadLocked: false };'
	+ slice('function takeSubject(', 'function renderThread(')
	+ slice('function canReplyTo(', '// The message blocks alone')
	+ '; return { takeSubject, threadSubject, canReplyTo, state };')();

let passed = 0, failed = 0;
function eq(label, actual, expected) {
	const same = JSON.stringify(actual) === JSON.stringify(expected);
	console.log('  ' + (same ? 'PASS' : 'FAIL') + ': ' + label + (same ? '' : ' (got ' + JSON.stringify(actual) + ')'));
	if (same) passed++; else failed++;
}
function after(t, messages) { h.takeSubject(t, messages); return [t.subject, h.threadSubject(t)]; }

console.log('== opened from a row drawn while locked ==');
eq('the readable subject', after({ latest_id: 7, subject: 'Sealed message' }, [{ id: 7, subject: 'Letter' }]), ['Letter', 'Letter']);
eq('the end-to-end one', after({ latest_id: '7', subject: '', fortress_placeholder: true }, [{ id: 7, subject: 'Letter' }]), ['Letter', 'Letter']);
console.log('== locked while open ==');
eq('the placeholder again', after({ latest_id: 7, subject: 'Letter' }, [{ id: 7, subject: 'Sealed message' }]), ['Sealed message', 'Sealed message']);
eq('the end-to-end one', after({ latest_id: 7, subject: 'Letter' }, [{ id: 7, fortress_placeholder: true }]), ['', 'Encrypted message']);
console.log('== which message ==');
eq('the newest, as the list shows', after({ latest_id: 9, subject: 'x' }, [{ id: 9, subject: 'Newest' }, { id: 7, subject: 'Re: older' }]), ['Newest', 'Newest']);
eq('a linked conversation with no row: the last', after({ subject: '' }, [{ id: 7, subject: 'First' }, { id: 9, subject: 'Last' }]), ['Last', 'Last']);
eq('no subject', after({ latest_id: 7 }, [{ id: 7, subject: '' }]), ['', '(no subject)']);
eq('nothing loaded keeps the row\'s', after({ latest_id: 7, subject: 'Row' }, []), ['Row', 'Row']);
console.log('== replying ==');
eq('a readable message can be answered', h.canReplyTo({ alias_id: 1 }), true);
h.state.threadLocked = true;
eq('a sealed conversation cannot: its sender is a placeholder', h.canReplyTo({ alias_id: 1 }), false);

console.log('RESULT: ' + (failed ? 'FAIL ' : 'PASS ') + passed + ' ' + failed);
process.exit(failed ? 1 : 0);
