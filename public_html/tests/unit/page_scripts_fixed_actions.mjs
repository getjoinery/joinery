/**
 * The scripts that serve more than one API action, run one by one in a stand-in
 * page: an action on the script's list is asked with the fields the list gives
 * it, and a name that is not on it is not asked at all.
 *
 * page_scripts_fixed_actions_test.php runs this and counts its lines.
 *
 * @version 1.0
 */
import fs from 'fs';
import vm from 'vm';
import path from 'path';
import { fileURLToPath } from 'url';
import { miniDom, gate } from '../lib/mini_dom.mjs';

const root = process.argv[2] || path.join(path.dirname(fileURLToPath(import.meta.url)), '../..');
const has = (file) => fs.existsSync(path.join(root, file));
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const { check, settle, finish } = gate();
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

const OTHER = '/api/v1/action/another_action';

/** The part of a script between two of its own lines. */
function slice(file, start, end) {
	const text = read(file);
	const from = text.indexOf(start);
	const to = text.indexOf(end, from);
	check(from >= 0 && to > from, file + ' still has: ' + start.trim());
	return text.slice(from, to);
}

/** joinery-api.js's own lookup. */
const listed = has('assets/js/joinery-api.js') && read('assets/js/joinery-api.js').includes('function listed(')
	? new Function(slice('assets/js/joinery-api.js', '// Where the site\'s actions are.', 'function post(') + '; return listed;')() : undefined;

/** A page holding what build(el) gives, with `file` run in it. What it asks is kept in `sent`; `add` is a plugin's line: [list, action, value]. */
function run(file, build, add) {
	const { window, document, el, Event } = miniDom('https://site.test/page');
	const sent = [];
	const ask = (action, body) => { sent.push([String(action).replace(/^\/api\/v1\/action\//, ''), body]); return new Promise(() => {}); };
	Object.assign(window, {
		window, sent, el, Event, CustomEvent: Event, URL, URLSearchParams, Intl, console: { log() {}, error() {} },
		joineryApi: { post: ask, postForm: ask, listed }, fetch: ask, joineryBrowserZone: () => 'UTC',
		setTimeout: (fn) => { fn(); return 0; }, clearTimeout() {}, confirm: () => true, prompt: () => 'typed',
	});
	build(el).forEach((n) => document.body.appendChild(n));
	document.readyState = 'loading';
	vm.runInNewContext(read(file), window);
	if (add && window[add[0]]) { window[add[0]][add[1]] = add[2]; }
	document.readyState = 'complete';
	document.dispatchEvent(new Event('DOMContentLoaded'));
	return window;
}

/** Each script is given a name on its list, and another. */
function both(label, asked, known, want) {
	check(same(asked(known), [want]), label + ': an action on its list is asked with its own fields', asked(known));
	check(same(asked(OTHER), []), label + ': any other is not asked', asked(OTHER));
}

// ---- the progress row ----
const card = (config) => run('assets/js/ceremony-batch.js', (el) => [el('div', { 'data-ceremony-batch': JSON.stringify({ remaining: 3, ...config }) })]).sent;
both('progress row', (action) => card({ action, payload: { folder_id: 12, extra: 1 } }), 'drive_level_batch', ['drive_level_batch', { folder_id: 12 }]);
check(same(card({ action: 'mailbox/seal_batch', payload: { alias_id: 4 } }), [['mailbox/seal_batch', { alias_id: 4 }]]), 'progress row: and so is the mailbox one');

// ---- the slot picker ----
const range = (sent) => sent.map(([action, body]) => { const { start, end, ...rest } = body; return [action, rest, !!(start && end)]; });
const slots = (address, add) => range(run('assets/js/slot-picker.js', (el) => [el('div', { class: 'joinery-slotpicker', id: 'sp1', 'data-slots': address }, [
	el('input', { class: 'slotpick-value' }), el('select', { class: 'slotpick-tz' }), el('div', { class: 'slotpick-month' }), el('div', { class: 'slotpick-grid' }), el('div', { class: 'slotpick-daylabel' }),
	el('div', { class: 'slotpick-timelist' })])], add).sent);
both('slot picker', (action) => slots(action + '?slug=intro&extra=1'), '/api/v1/action/bookings/booking_slots', ['bookings/booking_slots', { slug: 'intro' }, true]);
check(same(slots('/api/v1/action/my_plugin/open_times?room=2', ['joinerySlotSources', 'my_plugin/open_times', ['room']]), [['my_plugin/open_times', { room: '2' }, true]]),
	'slot picker: one that a plugin\'s own script added is asked');

// ---- the calendar grid ----
const grid = (feed, add) => range(run('assets/js/calendar-grid.js', (el) => [el('div', { class: 'joinery-calgrid', id: 'g1', 'data-feed': feed, 'data-initial': '2031-08-04', 'data-timezone': 'UTC' }, [
	el('button', { class: 'calgrid-today' }), el('div', { class: 'calgrid-title' }), el('div', { class: 'calgrid-body' })])], add).sent);
both('calendar grid', (feed) => grid(feed), '/api/v1/action/calendar_feed', ['calendar_feed', {}, true]);
check(same(grid('/api/v1/action/availability_preview'), [['availability_preview', {}, true]]), 'calendar grid: and so is the availability preview');
check(same(grid('/api/v1/action/my_plugin/my_feed', ['joineryCalendarFeeds', 'my_plugin/my_feed', true]), [['my_plugin/my_feed', {}, true]]),
	'calendar grid: one that a plugin\'s own script added is asked');

// ---- the search select ----
const search = (action, add) => {
	const page = run('assets/js/joinery-forms.js', (el) => [el('div', {}, [el('select', { id: 's1', 'data-jy-ajax-select': action })])], add);
	const box = page.document.querySelector('input');
	if (box) { box.value = 'ann'; box.dispatchEvent(new page.Event('input')); }
	return page.sent;
};
both('search select', (action) => search(action + '?includenone=1&extra=1'), '/api/v1/action/user_search', ['user_search', { includenone: '1', q: 'ann' }]);
check(same(search('/ajax/another?type=1'), []), 'search select: nor is an address that is no API action');
check(same(search('/api/v1/action/my_plugin/find_thing?kind=b', ['joinerySearchActions', 'my_plugin/find_thing', ['kind']]), [['my_plugin/find_thing', { kind: 'b', q: 'ann' }]]),
	'search select: one that a plugin\'s own script added is asked');

// ---- the image selector ----
const images = (endpoint) => {
	const page = run('assets/js/joinery-image-selector.js', (el) => [el('div', { id: 'imageselector-modal' })]);
	const part = (name) => page.el('div', { class: 'imageselector-' + name });
	const manager = page.ImageSelectorManager;
	manager.modal = page.el('div', {}, [page.el('input', { class: 'imageselector-search-input' }), part('grid'), part('loading'), part('empty'), part('load-more')]);
	manager.activeWrapper = page.el('div', { class: 'imageselector-wrapper', 'data-endpoint': endpoint, 'data-pagesize': '20' });
	manager.loading = false;
	manager.loadImages();
	return page.sent;
};
both('image selector', images, '/api/v1/action/image_list', ['image_list', { q: '', offset: 0, limit: 20 }]);
check(same(images('/ajax/another'), []), 'image selector: nor is an address that is no API action');

// ---- the remote validation rule ----
const validator = run('assets/js/joinery-validate.js', () => []);
const remote = (param, name) => { validator.sent.length = 0; validator.JoineryValidator.validators.remote.call({}, 'a value', { name: name || 'email' }, param); return validator.sent.slice(); };
both('remote rule', (url) => remote({ url, data: { extra: 1 }, dataFieldName: 'email' }), '/api/v1/action/email_available', ['email_available', { email: 'a value' }]);
check(same(remote({ url: '/api/v1/action/validate_server_file', data: { field: 'path' }, dataFieldName: 'value' }), [['validate_server_file', { field: 'path', value: 'a value' }]]), 'remote rule: and so is the server file check');
check(same(remote('/ajax/another'), []), 'remote rule: nor is an address that is no API action');
check(await Promise.race([validator.JoineryValidator.validators.remote.call({}, 'a value', { name: 'email' }, OTHER), settle()]) === true, 'remote rule: with no answer the field passes, and the server decides');

// ---- the Call button of a conversation ----
if (has('plugins/messenger/assets/js/messenger.js')) {
	const code = slice('plugins/messenger/assets/js/messenger.js', '// Call: start a call', '\tif (el.newBtn) {');
	const call = (action) => {
		const { document, el } = miniDom('https://site.test/profile/messenger');
		const button = el('button', { id: 'msgr-call', 'data-call-action': action });
		document.body.appendChild(button);
		const sent = [];
		new Function('el', 'state', 'window', 'api', 'fail', 'location', code)({ call: button }, { openId: 5 }, { joineryApi: { post(a, b) { sent.push([a, b]); return new Promise(() => {}); } } });
		button.click();
		return sent;
	};
	both('Call button', call, 'joinery_calls/call_start', ['joinery_calls/call_start', {}]);
	check(same(call('another_plugin/another_action'), []), 'Call button: nor is another action of a plugin');
}

// ---- the buttons of a signing request ----
if (has('plugins/sign/assets/js/sign-view.js')) {
	const press = (action, more) => {
		const page = run('plugins/sign/assets/js/sign-view.js', (el) => [el('div', { id: 'sign-view' }, [el('p', { id: 'sign-view-status' }),
			el('button', { 'data-sign-action': action, 'data-request': '9', 'data-signer': '3', 'data-undo': '1', ...more })])]);
		page.document.querySelector('button').click();
		return page.sent;
	};
	both('signing request', (action) => press(action === OTHER ? 'another_action' : action), 'request_remind', ['sign/request_remind', { request_id: 9 }]);
	check(same(press('request_email', { 'data-ask': 'New address?', 'data-ask-name': 'email' }), [['sign/request_email', { request_id: 9, signer: 3, email: 'typed' }]]), 'signing request: a new address goes with its signer');
	check(same(press('request_void', { 'data-ask': 'Why?', 'data-ask-name': 'another' }), [['sign/request_void', { request_id: 9 }]]), 'signing request: a typed line goes only under a field the action has');
	check(same(press('request_delete'), [['sign/request_delete', { request_id: 9, undo: 1 }]]), 'signing request: undoing a delete says so');
}

// ---- the star of a photo grid ----
const ownPath = new Function('window', slice('assets/js/base.js', 'function joinerySameSitePath(to) {', '// The data a page hands its script file') + '; return joinerySameSitePath;');
const star = (address) => {
	const page = run('assets/js/photo-grid.js', (el) => [
		el('script', { type: 'application/json', 'data-joinery-photo-grid': true }, [JSON.stringify({ prefix: 'p', entityType: 'post', entityId: 1, setPrimaryUrl: address })]),
		el('div', { id: 'p-grid' }, [el('button', { class: 'joinery-photo-set-primary-btn', 'data-photo-id': '8' })])]);
	const make = page.document.createElement;
	page.document.createElement = (tag) => { const n = make(tag); n.submit = () => page.sent.push([n.action, n.children.map((i) => i.name + '=' + i.value)]); return n; };
	page.joinerySameSitePath = ownPath(page);
	page.document.querySelector('button').click();
	return page.sent;
};
check(same(star('/admin/admin_post?pst_post_id=1'), [['/admin/admin_post?pst_post_id=1', ['action=set_primary_photo', 'photo_id=8']]]), 'photo grid: the star posts to a path on this site', star('/admin/admin_post?pst_post_id=1'));
check(same(star('https://elsewhere.test/admin/admin_post'), []), 'photo grid: and to no other');

// ---- what joineryApi takes ----
const api = (action, how) => {
	const { window, document, Event } = miniDom('https://site.test/page');
	const sent = [];
	Object.assign(document, { cookie: '' });
	vm.runInNewContext(read('assets/js/joinery-api.js'), Object.assign(window, { window, CustomEvent: Event, fetch: (url) => { sent.push(url); return new Promise(() => {}); } }));
	const answer = window.joineryApi[how || 'post'](action, {});
	answer.catch(() => { sent.push('refused'); });
	return settle().then(() => sent);
};
for (const [given, want] of [
	['calendar_feed', '/api/v1/action/calendar_feed'], ['store/checkout_apply_coupon', '/api/v1/action/store/checkout_apply_coupon'],
	['/api/v1/action/mailbox/send', '/api/v1/action/mailbox/send'], ['/api/v1/management/stats', '/api/v1/management/stats'],
	['/ajax/another', 'refused'], ['https://elsewhere.test/api/v1/action/a', 'refused'], ['//elsewhere.test/a', 'refused'],
	['/api/v1/../ajax/another', 'refused'], ['a/b/c', 'refused'], ['a?b=1', 'refused'], ['', 'refused'],
]) {
	const got = await api(given);
	check(same(got, [want]), 'joineryApi.post(' + JSON.stringify(given) + ') is ' + (want === 'refused' ? want : 'asked'), got);
}
check(same(await api('/ajax/another', 'postForm'), ['refused']), 'joineryApi.postForm() takes the same and no more');

// ---- ScrollDaddy's video links ----
if (has('theme/scrolldaddy/assets/js/main.js')) {
	const code = slice('theme/scrolldaddy/assets/js/main.js', '/* 7. Popup video', '/* 8.');
	const shown = (href) => {
		const { document, el, Event } = miniDom('https://site.test/');
		const link = el('a', { class: 'popup-video', href });
		link.href = href;
		document.body.appendChild(link);
		new Function('document', code)(document);
		const event = new Event('click');
		link.dispatchEvent(event);
		const frame = document.querySelector('iframe');
		const dialog = document.querySelector('dialog');
		return [event.defaultPrevented, frame ? frame.src : null, !!dialog && dialog.innerHTML.includes('elsewhere')];
	};
	const video = 'https://www.youtube.com/embed/_sI_Ps7JSEk?autoplay=1&rel=0';
	for (const href of ['https://www.youtube.com/watch?v=_sI_Ps7JSEk', 'https://youtu.be/_sI_Ps7JSEk?t=4', 'https://www.youtube.com/embed/_sI_Ps7JSEk']) {
		check(same(shown(href), [true, video, false]), 'video link: ' + href + ' plays in the page', shown(href));
	}
	for (const href of ['https://elsewhere.test/watch?v=abc', 'https://www.youtube.com.elsewhere.test/watch?v=abc', 'http://www.youtube.com/watch?v=abc']) {
		check(same(shown(href), [false, null, false]), 'video link: ' + href + ' stays a link', shown(href));
	}
}

finish();
