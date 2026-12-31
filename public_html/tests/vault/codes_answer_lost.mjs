/**
 * New recovery codes whose answer was lost (assets/js/vault-keyring.js
 * sendCodes()). The request that stores a set retires the old codes, so when
 * the connection drops the browser asks which set the server holds: codes that
 * were stored are shown, ones that were refused or never arrived are not, and
 * when the server cannot be asked they are shown as not certain.
 *
 * vault-crypto.js and vault-keyring.js run unchanged. Exit 0 = pass. Run by
 * codes_answer_lost_gate.sh.
 *
 * @version 1.0
 */

import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { webcrypto } from 'node:crypto';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (...p) => readFileSync(join(root, ...p), 'utf8');

let failed = 0;
function check(ok, label, detail) {
	console.log((ok ? 'PASS: ' : 'FAIL: ') + label + (ok || detail === undefined ? '' : ' (' + detail + ')'));
	if (!ok) failed++;
}

let reply = null, asked = 0;
globalThis.window = { crypto: webcrypto, console: { warn: () => {} } };
globalThis.joineryApi = { post: async (action) => { asked++; return reply(action); } };
globalThis.window.joineryApi = globalThis.joineryApi;
new Function(read('assets', 'vendor', 'noble', 'noble-post-quantum-xwing.min.js'))();
globalThis.window.JoineryPQ = globalThis.JoineryPQ;
new Function(read('assets', 'js', 'vault-crypto.js'))();
globalThis.VaultCrypto = globalThis.window.VaultCrypto;
new Function(read('assets', 'js', 'vault-keyring.js'))();
const VK = globalThis.window.VaultKeyring;

const holds = (id) => async () => ({ root: { code_set: id } });
const cut = async () => { throw new Error('Failed to fetch'); };
const status = (code) => async () => { throw Object.assign(new Error('HTTP ' + code), { status: code }); };
async function run(send, server) {
	reply = server; asked = 0;
	try { return { got: await VK.sendCodes('new', send, 0) }; } catch (e) { return { error: e }; }
}

let r = await run(async () => ({ ok: 1 }), holds('old'));
check(r.got && r.got.ok === 1 && asked === 0, 'an answer that arrives is the answer, and nothing more is asked');

r = await run(status(422), holds('new'));
check(r.error && r.error.status === 422 && asked === 0, 'a refusal is a refusal: no codes are shown');

r = await run(cut, holds('new'));
check(r.got && r.got.answer_lost && !r.got.unconfirmed, 'the connection dropped and the server holds the new set: the codes are shown');

r = await run(status(504), holds('new'));
check(r.got && r.got.answer_lost && !r.got.unconfirmed, 'the same when a proxy gave up waiting');

r = await run(cut, holds('old'));
check(r.error && /fetch/.test(r.error.message), 'the server still holds the old set: they are not shown');

let n = 0;
r = await run(status(504), async () => (++n < 3 ? holds('old')() : holds('new')()));
check(r.got && r.got.answer_lost, 'a request still at work when first asked about is waited for');

r = await run(cut, cut);
check(r.got && r.got.unconfirmed, 'the server cannot be asked at all: shown, as not certain');
check(/keep your old ones/.test(VK.CODES_UNCONFIRMED), 'with the words that say to keep both');

process.exit(failed ? 1 : 0);
