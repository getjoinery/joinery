/**
 * A passphrase with an accent, typed on two kinds of keyboard. One sends é as a
 * single character, the other as e and an accent: the same phrase to a person,
 * other bytes to Argon2id. New phrases are set in the composed form; an existing
 * one is tried composed, then as typed (VaultCrypto.passphraseForms()).
 *
 * vault-crypto.js, vault-keyring.js and the vendored Argon2 run unchanged, with
 * a stand-in for the server that holds what setup posts. Exit 0 = pass. Run by
 * passphrase_forms_gate.sh.
 *
 * @version 1.0
 */
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (...p) => readFileSync(join(root, ...p), 'utf8');
let failed = 0;
function check(ok, label, detail) {
	console.log((ok ? 'PASS: ' : 'FAIL: ') + label + (ok || detail === undefined ? '' : ' (' + detail + ')'));
	if (!ok) failed++;
}

globalThis.window = globalThis;
globalThis.self = globalThis;
{
	// The bundle's WASM handed over directly: its own Node branch wants a file.
	const bundle = join(root, 'assets', 'vendor', 'argon2', 'argon2-bundled.min.js');
	globalThis.Module = { wasmBinary: Buffer.from(readFileSync(bundle, 'utf8').match(/exports="(AGFzbQ[^"]+)"/)[1], 'base64') };
	globalThis.argon2 = createRequire(import.meta.url)(bundle);
}
let runs = 0;
const hash = globalThis.argon2.hash;
// Cheap settings: which bytes are hashed is the question here, not how slowly.
globalThis.argon2.hash = (o) => { runs++; return hash({ ...o, mem: 64, time: 1, parallelism: 1 }); };

const posts = [];
let refuse = false, answer = { ok: 1 };
globalThis.joineryApi = { post: async (action, body) => {
	posts.push({ action, body });
	if (refuse) throw Object.assign(new Error('Incorrect passphrase.'), { status: 422 });
	return answer;
} };
for (const f of [['assets', 'vendor', 'noble', 'noble-post-quantum-xwing.min.js'], ['assets', 'js', 'vault-crypto.js'], ['assets', 'js', 'vault-keyring.js']]) {
	new Function(read(...f)).call(globalThis);
}
const VC = globalThis.VaultCrypto, VK = globalThis.VaultKeyring;
const last = () => posts[posts.length - 1];

const composed = 'un café très léger'.normalize('NFC');
const split = composed.normalize('NFD');
const plain = 'correct horse battery';

// Windows' Vietnamese keyboard writes half of it composed: ê, then the tone.
const mixed = 'ti\u00ea\u0301ng vi\u00ea\u0323t nam';
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
check(composed !== split && same(VC.passphraseForms(split), [composed, split]) && same(VC.passphraseForms(composed), [composed, split]),
	'a phrase with accents: the composed form first, then the split one');
check(same(VC.passphraseForms(mixed), [mixed.normalize('NFC'), mixed.normalize('NFD'), mixed]), 'one written half and half is tried as typed as well');
check(same(VC.passphraseForms(plain), [plain]), 'a phrase without accents has one form');

/** A vault set up with a phrase, and the status the server would then answer. */
async function vaultSetWith(phrase) {
	await VK.setupVault({ acknowledged: true, passphrase: phrase });
	const b = last().body;
	return { kek: b.passphrase_kek, st: { root: { set_up: true, salt: b.root.salt, kdf_params: b.root.kdf_params, public_key: b.root.public_key, wrappings: b.root.wrappings } } };
}
/** The same vault as an earlier browser set it: the phrase hashed as typed. */
async function vaultSetAsTyped(phrase) {
	const forms = VC.passphraseForms;
	VC.passphraseForms = (p) => [String(p)];
	try { return await vaultSetWith(phrase); } finally { VC.passphraseForms = forms; }
}
async function unlock(v, phrase) {
	runs = 0;
	const r = await VK.passphraseUnlock(v.st, phrase);
	return { opened: !!r.rootSession, right: last().body.passphrase_kek === v.kek, runs };
}

let v = await vaultSetWith(split), r;
r = await unlock(v, composed);
check(r.opened && r.right && r.runs === 1, 'set as letters and accents, opened as one character each', JSON.stringify(r));
r = await unlock(v, split);
check(r.opened && r.right && r.runs === 1, 'and opened from the keyboard it was set on', JSON.stringify(r));

v = await vaultSetAsTyped(split);
let n = posts.length;
r = await unlock(v, split);
check(r.opened && r.right && r.runs === 2, 'a phrase stored as typed before this still opens', JSON.stringify(r));
check(posts.length === n + 1, 'with one try posted to the server, not two', posts.length - n);
r = await unlock(v, composed);
check(r.opened && r.right && r.runs === 2, 'and from a keyboard that writes one character each', JSON.stringify(r));
const half = await vaultSetAsTyped(mixed);
r = await unlock(half, mixed);
check(r.opened && r.right && r.runs === 3, 'so does one stored half and half', JSON.stringify(r));

r = await unlock(v, plain);
check(!r.opened && !r.right && r.runs === 1, 'a wrong phrase opens nothing, after one run', JSON.stringify(r));

const none = { kek: v.kek, st: { root: { ...v.st.root, wrappings: [] } } };
r = await unlock(none, split);
check(!r.opened && r.right, 'a root that holds no phrase: the account half goes as typed', JSON.stringify(r));
r = await unlock(none, composed);
check(!r.opened && last().body.passphrase_kek === VC.b64urlEncode((await VC.passphraseKeks(composed, v.st.root.salt, v.st.root.kdf_params)).account),
	'and as typed also when that is the form tried first');

refuse = true;
let said = '';
try { await VK.passphraseUnlock(v.st, split); } catch (e) { said = e.message; }
refuse = false;
check(said === 'Incorrect passphrase.', 'the server refuses: the refusal is passed on', said);
answer = { success: false, message: 'No.' };
const no = await VK.passphraseUnlock(v.st, split);
answer = { ok: 1 };
check(no.res.success === false && no.rootSession === null, 'a refusal that comes as an answer leaves no open root');

const e = await VK.enrolmentUnlocker(v.st, 'passphrase', split);
check(e.rootSession && e.unlocker.passphrase_kek === v.kek, 'confirming a change takes either form too');
const set = await VK.passphraseEnrolment(v.st.root, e.rootSession, split);
const again = await VC.passphraseKeks(composed, v.st.root.salt, v.st.root.kdf_params);
check(set.passphrase_kek === VC.b64urlEncode(again.account), 'a changed phrase is set in its composed form');
check(!!(await VK.openRootWith(v.st, 'passphrase', split)) && (await VK.openRootWith(v.st, 'passphrase', plain)) === null, 'opening the root alone: right and wrong');

// A content vault with a phrase of its own.
await VK.setup('passwords', { passphrase: split, recoveryCount: 1, acknowledged: true });
const own = last().body;
const st = { set_up: true, salt: own.salt, kdf_params: own.kdf_params, public_key: own.public_key, wrappings: own.wrappings };
check(!!(await VK.unlockWithPassphrase('passwords', composed, st)) && !!(await VK.unlockWithPassphrase('passwords', split, st)), 'a content vault opens from both');
said = '';
try { await VK.unlockWithPassphrase('passwords', plain, st); } catch (x) { said = x.message; }
check(said === 'Incorrect passphrase.', 'and refuses a wrong one', said);

process.exit(failed ? 1 : 0);
