/**
 * assets/js/checkout.js under Node: the coupon boxes and the sign-in box.
 *
 * The page is a stand-in (tests/lib/mini_dom.mjs) and so is the site's answer.
 *
 * @version 1.0
 */
import fs from 'fs';
import vm from 'vm';
import path from 'path';
import { fileURLToPath } from 'url';
import { miniDom, gate } from '../../../tests/lib/mini_dom.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const src = fs.readFileSync(process.argv[2] || path.join(here, '../assets/js/checkout.js'), 'utf8');
const { check, settle, finish } = gate();

const { window, document, el } = miniDom('https://site.test/cart/checkout');
const answers = [];
const sent = [];
const joineryApi = { post(action, body) { sent.push([action, body]); return answers.shift()(); } };
const error = el('div', { id: 'coupon_error', hidden: true });
const remove = el('a', { href: '#', 'data-co-remove-coupon': 'SPRING' }, ['x']);
const signIn = el('a', { href: '#', 'data-co-action': 'login' }, ['Log in']);
const close = el('button', { type: 'button', 'data-co-action': 'close-login' }, ['x']);
const contact = el('input', { type: 'email', id: 'contact_email', value: 'buyer@example.test' });
const email = el('input', { type: 'text', id: 'login_modal_email' });
const password = el('input', { type: 'password', id: 'login_modal_password' });
const modal = el('div', { id: 'login-modal', hidden: true }, [close, el('form', { action: '/login' }, [email, password])]);
document.body.appendChild(el('div', { 'data-co-checkout-url': '/cart/checkout', 'data-co-charge-url': '/cart_charge' },
	[contact, signIn, error, remove, modal]));
vm.runInNewContext(src, { window, document, joineryApi, history: window.history, console, setTimeout });

answers.push(() => Promise.reject(new Error('Your cart has changed.')));
remove.click();
await settle();
check(sent.length === 1 && sent[0][0] === 'store/checkout_remove_coupon' && sent[0][1].coupon_code === 'SPRING', 'pressing x asks for that coupon to be removed', sent);
check(!error.hidden && error.textContent === 'The coupon was not removed: Your cart has changed.', 'a coupon that stays says why', [error.hidden, error.textContent]);
check(window.location.reloads === 0, 'and the page is not loaded again');

answers.push(() => Promise.resolve({}));
remove.click();
check(error.hidden, 'the message goes when it is tried again');
await settle();
check(window.location.reloads === 1, 'a coupon that is removed loads the page again');

signIn.click();
check(!modal.hidden && email.value === 'buyer@example.test' && document.activeElement === password,
	'Log in opens the box with the address typed, ready for the password', [modal.hidden, email.value]);
close.click();
check(modal.hidden, 'x closes the box');
finish();
