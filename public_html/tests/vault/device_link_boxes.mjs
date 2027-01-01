/**
 * The approval page offers a vault only to a device that uses it, and keeps
 * what the person ticked (assets/js/device-link.js showBoxesFor, approve).
 *
 *  - What linking gives the device is said for a computer or for a signed-in
 *    app, by what the code says is asking.
 *  - A computer's code (the Drive app: vault_scopes ['drive']) shows the
 *    encrypted-folders box and hides the mail vault's.
 *  - A lookup that fails once at Approve hides the boxes but keeps the tick:
 *    Approve again sends Drive's sealed key (it was dropped once, and the
 *    computer was linked without the vault the person chose).
 *  - A code changed just before the click is the one that counts: the mail
 *    vault ticked for a phone is neither unlocked nor sealed for a computer.
 *  - A slow earlier lookup that answers late with another key, during the
 *    approval's key check or while a vault unlocks, changes nothing: every
 *    vault is sealed to the key the approval checked.
 *
 * device-link.js runs unchanged in a vm context with stand-ins for the page.
 *
 * Exit 0 = pass. Run by device_link_boxes_gate.sh.
 *
 * @version 1.1 - what the page says linking gives
 * @version 1.0
 */

import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { webcrypto } from 'node:crypto';
import vm from 'node:vm';

const here = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(join(here, '..', '..', 'assets', 'js', 'device-link.js'), 'utf8');

let failed = 0;
function check(ok, label, detail) {
	console.log((ok ? 'PASS: ' : 'FAIL: ') + label + (ok || detail === undefined ? '' : ' (' + detail + ')'));
	if (!ok) failed++;
}

async function page() {
	const el = (o) => Object.assign({ style: {}, hidden: false, listeners: {}, addEventListener(t, f) { this.listeners[t] = f; } }, o);
	const form = el({ joineryValidator: {} });
	const code = el({ name: 'code', value: '', closest: () => form });
	const drive = el({ name: 'enable_vault', checked: false, disabled: false });
	const mail = el({ name: 'vault_scope_mail', type: 'checkbox', checked: false, disabled: false });
	const driveWrap = el({}), mailWrap = el({});
	const byId = { dlkAlert: el({}), dlkDetails: el({}), dlkName: el({}), dlkPlatform: el({}), dlkIp: el({}), dlkDeny: el({}),
		dlkMeansComputer: el({ hidden: true }), dlkMeansApp: el({ hidden: true }),
		enable_vault_container: driveWrap, vault_scope_mail_container: mailWrap };
	const doc = {
		readyState: 'complete', addEventListener() {}, getElementById: (i) => byId[i] || null,
		querySelector: (q) => q.includes('"code"') ? code : q.includes('enable_vault') ? drive : null,
		querySelectorAll: (q) => q.includes('vault_scope_') && !q.includes('#dlkAlert') ? [mail] : [],
	};
	const key = Buffer.alloc(1216, 7).toString('base64'), nonce = Buffer.alloc(16, 9).toString('base64');
	const phoneKey = Buffer.alloc(1216, 5).toString('base64');
	let computer = '', phone = '';
	const state = { failNext: false, approvals: [], unlocked: [] };
	const api = { post: async (action, body) => {
		if (action === 'drive_device_link_info') {
			if (state.failNext) { state.failNext = false; throw new Error('Failed to fetch'); }
			const isPhone = body.code === phone;
			return { device_name: isPhone ? 'Phone' : 'PC', platform: isPhone ? 'ios' : 'windows', bound: isPhone,
				supports_vault: true, device_pubkey: isPhone ? phoneKey : key, code_nonce: nonce,
				vault_scopes: isPhone ? ['drive', 'mail'] : ['drive'] };
		}
		if (action === 'drive_device_link_approve') { state.approvals.push(body); return { device_name: 'PC' }; }
		throw new Error('unexpected ' + action);
	} };
	const sealed = { isOpen: () => false, lock() {}, session: async (scope) => { state.unlocked.push(scope); return { sealSecretKeyTo: async () => 'blob-' + scope }; } };
	const win = { joineryApi: api, document: doc, JoinerySealed: sealed, location: {} };
	const ctx = { window: win, document: doc, JoinerySealed: sealed, crypto: webcrypto,
		atob: (s) => Buffer.from(s, 'base64').toString('binary'),
		TextEncoder, Uint8Array, Promise, String, Array, Error, console, encodeURIComponent };
	vm.createContext(ctx);
	vm.runInContext(source, ctx);
	// The codes the page's own check accepts for these keys (keyIsTheCodes).
	computer = await win.JoineryDeviceLink.codeForKey(key, nonce);
	phone = await win.JoineryDeviceLink.codeForKey(phoneKey, nonce);
	const shown = (w) => w.style.display !== 'none';
	const type = async (c) => { code.value = c; await code.listeners.change(); };
	// The validator's submitHandler starts the approval and does not wait for
	// it, as on the page: give it time to finish.
	const approve = async () => { form.joineryValidator.submitHandler(); await new Promise((r) => setTimeout(r, 50)); };
	return { code, drive, mail, driveWrap, mailWrap, byId, state, computer, phone, shown, type, approve };
}

{
	const p = await page();
	check(!p.shown(p.driveWrap) && !p.shown(p.mailWrap), 'no vault box shows before a code says what is asking');
	await p.type(p.computer);
	check(p.shown(p.driveWrap) && !p.drive.disabled, 'a computer\'s code shows the encrypted-folders box');
	check(!p.shown(p.mailWrap) && !p.mail.checked, 'and hides the mail vault\'s, unticked');
}

{
	const p = await page();
	const said = () => [p.byId.dlkMeansComputer.hidden ? '' : 'computer', p.byId.dlkMeansApp.hidden ? '' : 'app'].join('');
	const before = said();
	await p.type(p.computer);
	const pc = said();
	await p.type(p.phone);
	const app = said();
	p.state.failNext = true;
	await p.type(p.computer);
	check(before === '' && pc === 'computer' && app === 'app' && said() === '',
		'the page says what linking gives the device that asks, and nothing while no code says which',
		JSON.stringify([before, pc, app, said()]));
}

{
	const p = await page();
	await p.type(p.computer);
	p.drive.checked = true;
	p.state.failNext = true;
	await p.approve();
	check(p.state.approvals.length === 0, 'a lookup that fails at Approve sends nothing', JSON.stringify(p.state.approvals));
	check(p.drive.checked, 'and keeps the tick on the encrypted-folders box');
	await p.approve();
	const sent = p.state.approvals[0] || {};
	check(sent.enable_vault === true && sent.sealed_vault_key === 'blob-drive',
		'Approve again sends Drive\'s sealed key', JSON.stringify(sent));
}

{
	const p = await page();
	await p.type(p.phone);
	check(p.shown(p.mailWrap), 'a signed-in phone\'s code shows the mail vault\'s box');
	p.mail.checked = true;
	p.code.value = p.computer;   // changed just before the click, with no change event
	await p.approve();
	const sent = p.state.approvals[0] || {};
	check(p.state.unlocked.indexOf('mail') === -1 && sent.sealed_vault_keys === undefined,
		'a code changed before the click: the mail vault is neither unlocked nor sealed for the computer',
		JSON.stringify({ unlocked: p.state.unlocked, sent }));
	check(!p.mail.checked && !p.shown(p.mailWrap), 'and its box is unticked and hidden');
}

// An earlier lookup (the one leaving the code field starts) answers late, with
// another key: during the approval's check of its own key, or while the first
// vault unlocks. Every seal goes to the key the approval checked.
for (const when of ['during the code check', 'while the first vault unlocks']) {
	const el = (o) => Object.assign({ style: {}, hidden: false, listeners: {}, addEventListener(t, f) { this.listeners[t] = f; } }, o);
	const form = el({ joineryValidator: {} }), code = el({ name: 'code', value: '', closest: () => form });
	const drive = el({ name: 'enable_vault', checked: false, disabled: false });
	const mail = el({ name: 'vault_scope_mail', type: 'checkbox', checked: false, disabled: false });
	const byId = { dlkAlert: el({}), dlkDetails: el({}), dlkName: el({}), dlkPlatform: el({}), dlkIp: el({}), dlkDeny: el({}),
		enable_vault_container: el({}), vault_scope_mail_container: el({}) };
	const doc = { readyState: 'complete', addEventListener() {}, getElementById: (i) => byId[i] || null,
		querySelector: (q) => q.includes('"code"') ? code : q.includes('enable_vault') ? drive : null,
		querySelectorAll: (q) => q.includes('vault_scope_') && !q.includes('#dlkAlert') ? [mail] : [] };
	const good = Buffer.alloc(1216, 5).toString('base64'), other = Buffer.alloc(1216, 7).toString('base64');
	const nonce = Buffer.alloc(16, 9).toString('base64');
	const info = (k) => ({ device_name: 'Phone', platform: 'ios', bound: true, supports_vault: true, device_pubkey: k,
		code_nonce: nonce, vault_scopes: ['drive', 'mail'] });
	let hold = false, late = null, armed = false;
	const sealedTo = [];
	const api = { post: async (action) => {
		if (action === 'drive_device_link_info') {
			if (hold) { hold = false; await new Promise((r) => { late = r; }); return info(other); }
			return info(good);
		}
		return { device_name: 'Phone' };
	} };
	const sealed = { isOpen: () => false, lock() {}, session: async (scope) => {
		if (when.startsWith('while') && late) { late(); late = null; }
		await new Promise((r) => setTimeout(r, 20));
		return { sealSecretKeyTo: async (k) => { sealedTo.push(scope + (k === good ? ':checked' : ':OTHER')); return 'blob'; } };
	} };
	const subtle = { digest: async (...x) => {
		if (when.startsWith('during') && late && armed) { late(); late = null; await new Promise((r) => setTimeout(r, 10)); }
		return webcrypto.subtle.digest(...x);
	} };
	const win = { joineryApi: api, document: doc, JoinerySealed: sealed, location: {} };
	const ctx = { window: win, document: doc, JoinerySealed: sealed, crypto: { subtle },
		atob: (x) => Buffer.from(x, 'base64').toString('binary'),
		TextEncoder, Uint8Array, Promise, String, Array, Error, console, encodeURIComponent };
	vm.createContext(ctx);
	vm.runInContext(source, ctx);
	code.value = await win.JoineryDeviceLink.codeForKey(good, nonce);
	await code.listeners.change();
	drive.checked = mail.checked = true;
	const right = code.value;
	hold = true;
	code.value = '00000000';
	code.listeners.blur();   // another code's lookup, slow to answer; the right code is back before the press
	code.value = right;
	armed = true;
	form.joineryValidator.submitHandler();
	await new Promise((r) => setTimeout(r, 300));
	check(sealedTo.join(',') === 'drive:checked,mail:checked',
		'a late answer ' + when + ': both vaults are sealed to the key the approval checked', JSON.stringify(sealedTo));
}

{
	const p = await page();
	p.code.value = p.computer;
	p.code.listeners.change();
	const pressed = p.approve();
	p.code.listeners.blur();   // the field, or the window, loses focus while the approval looks the code up
	await pressed;
	check(p.state.approvals.length === 1, 'leaving the field while the approval looks its code up does not drop the press',
		JSON.stringify({ approvals: p.state.approvals, said: p.byId.dlkAlert.textContent }));
}

if (failed) {
	console.log(failed + ' check(s) failed');
	process.exit(1);
}
console.log('all checks passed');
