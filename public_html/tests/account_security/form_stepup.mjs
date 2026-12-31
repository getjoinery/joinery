/**
 * Runs assets/js/passkeys.js under Node as a page with gated forms would: a
 * page that writes the #form-stepup block needs no script of its own; a form
 * is confirmed only when one is owed, again once the one given has run out,
 * and only when a field it names was changed; and a form left for
 * /profile/verify-stepup is sent on return, however long finding a phone took.
 *
 * Exit 0 = pass. Run by form_stepup_gate.sh.
 *
 * @version 1.0
 */
import fs from 'node:fs';
import vm from 'node:vm';
import { miniDom, gate } from '../lib/mini_dom.mjs';

const { check, settle, finish } = gate();
const script = fs.readFileSync(new URL('../../assets/js/passkeys.js', import.meta.url), 'utf8');

/** One page: a form with an address and a phone, the address gated. */
function page(cfg, { when = 'usr_email_new', kept = {}, referrer = '', path = '/profile/account_edit', refuse = false } = {}) {
	const { window, document, el, Event } = miniDom('https://site.test' + path);
	const email = el('input', { name: 'usr_email_new', value: 'old@example.test' });
	const phone = el('input', { name: 'usr_phone', value: '1' });
	const form = el('form', Object.assign({ 'data-stepup': 'account_edit' }, when ? { 'data-stepup-when': when } : {}), [email, phone]);
	for (const box of [email, phone]) Object.defineProperties(box, { defaultValue: { get() { return box.attrs.value; } }, name: { value: box.attrs.name }, type: { value: 'text' } });
	form.elements = Object.assign([email, phone], { usr_email_new: email, usr_phone: phone });
	document.body.appendChild(form);
	document.referrer = referrer;
	const p = { form, email, phone, now: 1000000, posted: 0, asked: 0, kept };
	const submit = () => { const e = new Event('submit'); form.dispatchEvent(e); if (!e.defaultPrevented) p.posted++; return e; };
	form.requestSubmit = submit;
	p.submit = async () => { submit(); await settle(); await new Promise((r) => setTimeout(r, 5)); };
	window.PublicKeyCredential = function () {};
	const credential = { id: 'a', rawId: new ArrayBuffer(1), type: 'public-key', getClientExtensionResults: () => ({}),
		response: { clientDataJSON: new ArrayBuffer(1), authenticatorData: new ArrayBuffer(1), signature: new ArrayBuffer(1), userHandle: null } };
	const navigator = { credentials: { create() {}, get: async () => { p.asked++; if (refuse) { const e = new Error('no'); e.name = 'NotAllowedError'; throw e; } return credential; } } };
	window.joineryApi = { post: async (action) => (action === 'passkey_stepup_options' ? { options: { challenge: 'AA', allowCredentials: [{ id: 'YQ', type: 'public-key' }] } } : { success: true }) };
	window.joineryPageData = (name) => (name === 'form-stepup' ? cfg : null);
	const store = (box) => ({ getItem: (k) => (k in box ? box[k] : null), setItem: (k, v) => { box[k] = String(v); }, removeItem: (k) => { delete box[k]; } });
	class Clock extends Date { static now() { return p.now; } }
	const location = { pathname: path, origin: 'https://site.test' };
	vm.runInNewContext(script, { window, document, navigator, location, URL, setTimeout, clearTimeout, performance, atob, btoa, console, Date: Clock,
		joineryPageData: window.joineryPageData, sessionStorage: store(kept), localStorage: store({}), fetch: async () => ({ ok: true }) });
	return p;
}

let p = page({ needed: true, lasts: 0, passkey: true });
await p.submit();
check(p.asked === 0 && p.posted === 1, 'only the phone would change: nothing is asked', p);
p = page({ needed: true, lasts: 0, passkey: true });
p.email.value = 'new@example.test';
await p.submit();
check(p.asked === 1 && p.posted === 1, 'the address changed: confirmed in place, then sent once', { asked: p.asked, posted: p.posted });

p = page({ needed: false, lasts: 200, passkey: true }, { when: '' });
await p.submit();
check(p.asked === 0 && p.posted === 1, 'confirmed a moment ago: not asked again');
p = page({ needed: false, lasts: 200, passkey: true }, { when: '' });
p.now += 190000;
await p.submit();
check(p.asked === 1 && p.posted === 1, 'the page stood open until it ran out: asked again', { asked: p.asked, posted: p.posted });
p = page({ needed: false, lasts: null, passkey: false }, { when: '' });
p.now += 9000000;
await p.submit();
check(p.asked === 0 && p.posted === 1 && !Object.keys(p.kept).length, 'an account with no second factor is never asked');

p = page({ needed: true, lasts: 0, passkey: false });
p.email.value = 'new@example.test';
await p.submit();
check(p.posted === 1 && /new@example\.test/.test(JSON.stringify(p.kept)), 'no passkey here: the form is kept and the server sends the person to confirm', p.kept);
const kept = p.kept;
const left = p.now;
const back = (age, referrer, needed) => {
	const mine = Object.assign({}, kept);
	const one = JSON.parse(mine.joinery_stepup_form_resume);
	mine.joinery_stepup_form_resume = JSON.stringify(Object.assign(one, { t: 1000000 - age * 1000 }));
	return page({ needed, lasts: needed ? 0 : 299, passkey: false }, { kept: mine, referrer });
};
check(left === 1000000, 'fixture: the clock stood still');
p = back(600, 'https://site.test/profile/verify-stepup?return=x', false);
await settle(); await new Promise((r) => setTimeout(r, 5));
check(p.posted === 1 && p.email.value === 'new@example.test', 'back from confirming ten minutes later: filled in and sent', { posted: p.posted, email: p.email.value });
p = back(600, 'https://site.test/profile', false);
await settle(); await new Promise((r) => setTimeout(r, 5));
check(p.posted === 0 && p.email.value === 'old@example.test', 'a visit from elsewhere ten minutes later sends nothing', { posted: p.posted, email: p.email.value });
p = back(5, 'https://site.test/profile/verify-stepup', true);
await settle(); await new Promise((r) => setTimeout(r, 5));
check(p.posted === 0 && p.email.value === 'new@example.test', 'back without confirming: filled in, not sent', { posted: p.posted, email: p.email.value });

finish();
