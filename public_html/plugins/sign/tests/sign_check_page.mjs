/**
 * Runs assets/js/sign-check.js under Node, as the Check a document page would
 * in a browser. Not a test: sign_check_test.php starts it.
 *
 * node sign_check_page.mjs FILE...
 *
 * Prints a JSON list with, for each file: `sent` (the body the script posted,
 * or null) and `shown` (what the page says, after an answer whose title is
 * TITLE and whose one fact is LABEL / VALUE).
 */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { miniDom } from '../../../tests/lib/mini_dom.mjs';

const script = fs.readFileSync(new URL('../assets/js/sign-check.js', import.meta.url), 'utf8');
const out = [];
for (const name of process.argv.slice(2)) {
	const { window, document, el, Event } = miniDom();
	const root = el('div', { id: 'sign-check' });
	document.body.appendChild(root);
	let sent = null;
	window.crypto = globalThis.crypto;
	window.joineryApi = {
		post: (action, body) => {
			sent = { action, body };
			return Promise.resolve({ result: 'genuine', title: 'TITLE', message: 'MESSAGE', facts: [{ label: 'LABEL', value: 'VALUE' }] });
		},
	};
	vm.runInNewContext(script, { window, document, crypto: globalThis.crypto, btoa, Uint8Array, Promise, Array, String, Error });
	const input = root.querySelector('input');
	const bytes = fs.readFileSync(name);
	input.files = [{ name: path.basename(name), arrayBuffer: async () => bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.length) }];
	input.dispatchEvent(new Event('change'));
	for (let i = 0; i < 400 && !root.querySelector('.jy-sign-check-answer'); i++) {
		await new Promise((resolve) => setTimeout(resolve, 10));
	}
	out.push({ sent, shown: root.textContent });
}
console.log(JSON.stringify(out));
