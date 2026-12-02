/**
 * The browser half of the vault proof (assets/js/vault-crypto.js answerProof,
 * assets/js/vault-keyring.js prove; includes/FortressProof.php).
 *
 * Pins: the answer is HMAC-SHA256 of the change keyed by the opened bytes, the
 * same vector tests/vault/fortress_proof_test.php pins on the server; a
 * challenge opens only under the proof's own scope, so neither the key-seal
 * opener (a share re-wrap) nor the operator-challenge opener opens it, and the
 * proof opener opens no key seal; prove() answers only the change it asked
 * for, sealed to its own session's key; a locked session answers nothing.
 *
 * The vendored X-Wing, vault-crypto.js and vault-keyring.js run unchanged.
 *
 * Exit 0 = pass. Run by vault_proof_gate.sh.
 *
 * @version 1.0
 */

import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { webcrypto } from 'node:crypto';

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '..', '..');
const read = (...p) => readFileSync(join(root, ...p), 'utf8');

let failed = 0;
function check(ok, label, detail) {
	console.log((ok ? 'PASS: ' : 'FAIL: ') + label + (ok || detail === undefined ? '' : ' (' + detail + ')'));
	if (!ok) failed++;
}
async function refusal(p) { try { await p; return null; } catch (e) { return e; } }

let reply = null;
const posted = [];
globalThis.window = { crypto: webcrypto, console: { warn: () => {} } };
globalThis.joineryApi = { post: async (action, body) => { posted.push({ action, body }); return reply(action, body); } };
globalThis.window.joineryApi = globalThis.joineryApi;
new Function(read('assets', 'vendor', 'noble', 'noble-post-quantum-xwing.min.js'))();
globalThis.window.JoineryPQ = globalThis.JoineryPQ;
new Function(read('assets', 'js', 'vault-crypto.js'))();
globalThis.VaultCrypto = globalThis.window.VaultCrypto;
new Function(read('assets', 'js', 'vault-keyring.js'))();
const VC = globalThis.window.VaultCrypto;
const VK = globalThis.window.VaultKeyring;

const owner = await VC.generateVaultKeypair();
const other = await VC.generateVaultKeypair();
const ones = new Uint8Array(32).fill(1);
const CHANGE = '{"v":"joinery.vault-proof|v1","user":7,"action":"vault.begin","rows":[["vault",9]],"values":{"public_key":"K","scope":"drive"}}';
const seal = (bytes, pub, scope) => VC.sealV2With(bytes, pub, scope, null, null);

// ---- the answer -------------------------------------------------------------
const box = await seal(ones, owner.publicKeyB64, VC.PROOF_SCOPE);
check(await VC.answerProof(box, owner.secretKeyBytes, owner.publicKeyB64, CHANGE) === '0hhQgL2r6LAl+Bc3nWmuQH/hmtQxJPKNvjuTfTbawqQ=',
	'the answer matches the server\'s vector: HMAC-SHA256 of the change keyed by the bytes');
check(await refusal(VC.answerProof(box, other.secretKeyBytes, owner.publicKeyB64, CHANGE)) !== null, 'another secret does not answer it');

// ---- the scope keeps it apart -------------------------------------------------
check(await refusal(VC.openFromSecretKey(box, owner.secretKeyBytes, owner.publicKeyB64)) !== null,
	'the key-seal opener (a share re-wrap) does not open a challenge (F6)');
check(await refusal(VC.openChallenge(box, owner.secretKeyBytes, owner.publicKeyB64, VC.PROOF_SCOPE)) !== null,
	'nor does the operator-challenge opener');
const keySeal = await VC.sealToPublicKey(ones, owner.publicKeyB64);
check(await refusal(VC.answerProof(keySeal, owner.secretKeyBytes, owner.publicKeyB64, CHANGE)) !== null,
	'the proof opener opens no key seal: a file\'s wrapped key cannot be turned into an answer');

// ---- prove() -----------------------------------------------------------------
const session = VK.sessionFrom('drive', new Uint8Array(owner.secretKeyBytes), owner.publicKeyB64);
const serverChange = (body, edit) => {
	const values = Object.assign({}, body.values, edit || {});
	const sorted = {};
	Object.keys(values).sort().forEach((k) => { sorted[k] = values[k]; });
	return JSON.stringify({ v: 'joinery.vault-proof|v1', user: 7, action: body.action, rows: body.rows.map((r) => [r.fact, r.id]), values: sorted });
};
const challengeFor = async (body, opts) => {
	opts = opts || {};
	const bytes = VC.randomBytes(32);
	const change = serverChange(body, opts.edit);
	const pub = opts.pub || owner.publicKeyB64;
	return { id: 'c1', challenge: await seal(bytes, pub, VC.PROOF_SCOPE), change, public_key: pub, bytes };
};
let issued = null;
reply = async (action, body) => { issued = await challengeFor(body); return issued; };
const proof = await VK.prove(session, 'vault.begin', [['vault', 9]], { scope: 'drive', public_key: 'NEWKEY' });
const key = await webcrypto.subtle.importKey('raw', issued.bytes, { name: 'HMAC', hash: 'SHA-256' }, false, ['verify']);
check(proof.id === 'c1' && await webcrypto.subtle.verify('HMAC', key, Buffer.from(proof.mac, 'base64'), new TextEncoder().encode(issued.change)),
	'prove() answers the challenge for the change it asked');
check(posted[0].action === 'vault_proof_challenge' && posted[0].body.rows[0].fact === 'vault' && posted[0].body.rows[0].id === 9,
	'it asks vault_proof_challenge, naming each row as {fact, id}');

reply = async (action, body) => challengeFor(body, { edit: { public_key: 'ATTACKERKEY' } });
check(await refusal(VK.prove(session, 'vault.begin', [['vault', 9]], { scope: 'drive', public_key: 'NEWKEY' })) !== null,
	'a challenge for a change other than the one asked is not answered');
check(await VK.tryProve(session, 'vault.begin', [['vault', 9]], { scope: 'drive', public_key: 'NEWKEY' }) === null,
	'and tryProve() gives no proof for it');
reply = async (action, body) => challengeFor(body, { pub: other.publicKeyB64 });
check(await refusal(VK.prove(session, 'vault.begin', [['vault', 9]], { scope: 'drive', public_key: 'NEWKEY' })) !== null,
	'a challenge sealed to another key is not answered');

reply = async () => { throw new Error('There is no session to keep the challenge in.'); };
const siteFault = await refusal(VK.tryProve(session, 'vault.begin', [['vault', 9]], { scope: 'drive', public_key: 'NEWKEY' }));
check(siteFault !== null && siteFault.siteFault === true && siteFault.message.indexOf('no session') !== -1,
	'a server that will not make a challenge stops the change: tryProve() throws, naming why');

session.lock();
check(await refusal(session.answerProof(box, CHANGE)) !== null, 'a locked session answers nothing');

if (failed) {
	console.log(failed + ' check(s) failed');
	process.exit(1);
}
console.log('all checks passed');
