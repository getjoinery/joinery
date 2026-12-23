/**
 * assets/js/calendar-page.js and calendar-grid.js under Node.
 *
 * - "More options" takes what was typed in the create popover to the full form,
 *   through the tab's storage and never the address; it is used once, by the
 *   person who typed it, and any other new entry starts empty.
 * - A cancelled or tentative entry looks it in the month and the week, and says
 *   it: to a screen reader in the grid, in words in the view popover.
 *
 * The pages, the site's answers and the tab's storage are stand-ins.
 *
 * @version 1.0
 */
import fs from 'fs';
import vm from 'vm';
import path from 'path';
import { fileURLToPath } from 'url';
import { miniDom, gate } from '../lib/mini_dom.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = process.argv[2] || path.join(here, '../..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const pageSrc = read('assets/js/calendar-page.js');
const gridSrc = read('assets/js/calendar-grid.js');
const { check, settle, finish } = gate();

/** One tab's storage: it outlives each page. */
const storage = (broken) => {
	const kept = {};
	const use = (fn) => (...a) => { if (broken) { throw new Error('SecurityError'); } return fn(...a); };
	return { kept, getItem: use((k) => (k in kept ? kept[k] : null)), setItem: use((k, v) => { kept[k] = String(v); }), removeItem: use((k) => { delete kept[k]; }) };
};

/** The calendar page opened with this config; `form` draws the full form for a new entry. */
function open(sessionStorage, config, form) {
	const { window, document, el, Event } = miniDom('https://site.test/profile/calendar');
	const make = document.createElement;
	document.createElement = (tag) => { const n = make(tag); n.style.setProperty = (k, v) => { n.style[k] = v; }; return n; };
	const box = (type, name, more) => { const n = el('input', { type, name, ...more }); n.type = type; return n; };
	const div = (id, more) => el('div', { id, ...more });
	const button = (id) => el('button', { id, type: 'button' });
	const lines = ['when', 'status', 'zone', 'repeats', 'location', 'link', 'notes'].map((n) => div('cal-popup-' + n));
	const body = [div('cal-popup', {}), div('cal-popup-title'), div('cal-popup-error'), button('cal-popup-edit'), button('cal-popup-delete'),
		button('cal-popup-more'), button('cal-popup-close'), el('div', { id: 'cal-popup-view' }, [...lines, div('cal-popup-locked')]),
		el('form', { id: 'cal-pop-form' }, [box('hidden', 'action'), box('hidden', 'entry_id'), box('text', 'entry_title'), box('date', 'entry_date'),
			box('checkbox', 'entry_all_day'), div('cal-pop-times'), box('time', 'entry_start'), box('time', 'entry_end'), box('text', 'entry_location'), box('checkbox', 'entry_blocks')])];
	if (form) {
		const times = (name) => el('select', { name }, ['', '09:00:00', '09:30:00', '10:30:00', '11:00:00'].map((t) => el('option', { value: t }, [t || '--'])));
		body.push(el('form', { id: 'form1' }, [box('text', 'entry_title'), box('date', 'entry_date', { value: config.new_entry_date }), box('checkbox', 'entry_all_day'),
			times('entry_start'), times('entry_end'), box('text', 'entry_location'), box('checkbox', 'entry_blocks')]));
	}
	body.forEach((n) => document.body.appendChild(n));
	window.joineryPageData = () => ({ tz: 'UTC', back_url: '/profile/calendar', occurrence_date: '', level_remaining: 0, new_entry_date: null, ...config });
	const joineryApi = { post: async () => ({ entry: { notes: '', recurrence_description: '' } }), reportLink: () => null };
	vm.runInNewContext(pageSrc, { window, document, sessionStorage, joineryApi, joineryPageData: window.joineryPageData, JoineryModal: {}, CustomEvent: Event, Event, Intl, Date, URL, console, setTimeout });
	const field = (formId, name) => document.querySelector('#' + formId + ' [name="' + name + '"]');
	return { window, document, el, Event, field };
}
const filled = (page) => ['entry_title', 'entry_location', 'entry_start', 'entry_end'].map((n) => page.field('form1', n).value)
	.concat(page.field('form1', 'entry_all_day').checked, page.field('form1', 'entry_blocks').checked);
const EMPTY = ['', '', '', '', false, false];
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

/** A day is clicked, an entry typed, and "More options" pressed. */
function typeAndGoOn(sessionStorage, viewer) {
	const page = open(sessionStorage, { viewer }, false);
	page.document.dispatchEvent(new page.Event('calendardayclick', { detail: { date: '2031-08-04', targetRect: { left: 0, top: 0, bottom: 0 } } }));
	page.field('cal-pop-form', 'entry_title').value = '9:15am Dentist, root canal';
	page.field('cal-pop-form', 'entry_title').dispatchEvent(new page.Event('input'));
	page.field('cal-pop-form', 'entry_end').value = '10:45';
	page.field('cal-pop-form', 'entry_location').value = '12 Main St';
	page.field('cal-pop-form', 'entry_blocks').checked = true;
	page.document.getElementById('cal-popup-more').click();
	return page.window.location.href;
}

// ---- "More options" ----
let tab = storage();
const went = typeAndGoOn(tab, 7);
check(went === '/profile/calendar?d=2031-08-04', 'the address carries the date and nothing that was typed', went);
let page = open(tab, { viewer: 7, new_entry_date: '2031-08-04' }, true);
check(same(filled(page), ['Dentist, root canal', '12 Main St', '09:15:00', '10:45:00', false, true]), 'the full form has the title, the place, the times and the box as typed', filled(page));
const starts = page.field('form1', 'entry_start').querySelectorAll('option').map((o) => o.textContent);
check(same(starts, ['--', '09:00:00', '9:15 AM', '09:30:00', '10:30:00', '11:00:00']), 'a time off the half hour takes its place in the list', starts);
check(same(tab.kept, {}), 'nothing of it is kept in the tab', tab.kept);
page = open(tab, { viewer: 7, new_entry_date: '2031-08-04' }, true);
check(same(filled(page), EMPTY), 'the same page opened again starts empty', filled(page));

typeAndGoOn(tab, 7);
page = open(tab, { viewer: 8, new_entry_date: '2031-08-04' }, true);
check(same(filled(page), EMPTY) && same(tab.kept, {}), 'someone else who signs in in that tab does not get it, and it is gone', [filled(page), tab.kept]);

typeAndGoOn(tab, 7);
open(tab, { viewer: 7 }, false);
page = open(tab, { viewer: 7, new_entry_date: '2031-08-04' }, true);
check(same(filled(page), EMPTY), 'a calendar page without the form throws it away', filled(page));

typeAndGoOn(tab, 7);
page = open(tab, { viewer: 7, new_entry_date: '2031-08-05' }, true);
check(same(filled(page), EMPTY), 'a new entry on another day starts empty', filled(page));

tab = storage(true);
check(typeAndGoOn(tab, 7) === '/profile/calendar?d=2031-08-04', 'a browser that keeps nothing still opens the form on the date');
page = open(tab, { viewer: 7, new_entry_date: '2031-08-04' }, true);
check(same(filled(page), EMPTY), 'which is then empty');

// ---- cancelled and tentative ----
const item = (hour, title, status) => ({ start: '2031-08-04 ' + hour + ':00:00', end: '2031-08-04 ' + hour + ':30:00', title, status, color: '#2563eb', all_day: false, source_key: 'native:cal-' + hour, entry_id: 1 });
const items = [item('09', 'Standup', 'confirmed'), item('10', 'Lunch', 'cancelled'), item('11', 'Call', 'tentative')];
page = open(storage(), { viewer: 7 }, false);
const grid = page.el('div', { class: 'joinery-calgrid', id: 'g', 'data-view': 'month', 'data-initial': '2031-08-04', 'data-timezone': 'UTC' }, [
	page.el('script', { class: 'calgrid-items' }, [JSON.stringify(items)]), page.el('button', { class: 'calgrid-today' }), page.el('span', { class: 'calgrid-title' }),
	page.el('button', { class: 'calgrid-view', 'data-v': 'week' }), page.el('div', { class: 'calgrid-body' })]);
page.document.body.appendChild(grid);
vm.runInNewContext(gridSrc, { window: page.window, document: page.document, CustomEvent: page.Event, Intl, Date, JSON, console, joineryApi: {} });
const chips = () => grid.querySelectorAll('.calgrid-chip').map((c) => ({ c, look: c.className.split(' ').filter((n) => n === 'is-cancelled' || n === 'is-tentative').join(' '),
	said: (c.querySelector('.jy-sr-only') || { textContent: '' }).textContent, tip: c.title }));
for (const view of ['month', 'week']) {
	if (view === 'week') { grid.querySelector('.calgrid-view').click(); }
	const [plain, off, maybe] = chips();
	check(plain && plain.look === '' && plain.said === '' && !/Confirmed/i.test(plain.tip), 'the ' + view + ': an ordinary entry is as it was', plain && [plain.look, plain.said, plain.tip]);
	check(off && off.look === 'is-cancelled' && off.said === 'Cancelled: ' && off.tip.endsWith('Cancelled'), 'a cancelled one looks it and says it', off && [off.look, off.said, off.tip]);
	check(maybe && maybe.look === 'is-tentative' && maybe.said === 'Tentative: ' && maybe.tip.endsWith('Tentative'), 'and a tentative one', maybe && [maybe.look, maybe.said, maybe.tip]);
}
const status = page.document.getElementById('cal-popup-status');
const details = async (i) => { chips()[i].c.click(); await settle(); return status.hidden ? null : status.textContent; };
check(await details(1) === 'Cancelled', 'the details of the cancelled one say Cancelled', status.textContent);
check(await details(2) === 'Tentative', 'those of the tentative one Tentative', status.textContent);
check(await details(0) === null, 'and those of an ordinary one nothing', status.textContent);
const css = read('assets/css/joinery-styles.css');
check(/\.calgrid-chip\.is-cancelled \{[^}]*text-decoration: line-through/.test(css), 'cancelled is struck through');
check(/\.calgrid-chip\.is-tentative \{[^}]*border: 1px dashed/.test(css), 'tentative has a dashed outline');
finish();
