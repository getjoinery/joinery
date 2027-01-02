/**
 * assets/js/calendar-page.js and calendar-grid.js under Node.
 *
 * - "More options" takes what was typed in the create popover to the full form,
 *   through the tab's storage and never the address; it is used once, by the
 *   person who typed it, and any other new entry starts empty.
 * - A cancelled or tentative entry looks it in the month and the week, and says
 *   it: to a screen reader in the grid, in words in the view popover.
 * - The list of calendars: changes go out one at a time and the list is drawn when
 *   the last has answered; a refused one puts the box back and says why. Which
 *   calendar is asked, and told, when there is more than one.
 * - Its forms work whatever else the kit's one dialog held in between, and a
 *   calendar the page takes for empty is deleted without deleting an entry.
 * - Of two replies from the feed only the one asked for last is drawn.
 * - Both forms have an end date; a new start date moves it along, also while the
 *   year is still being typed.
 * - An entry over several days is one bar per week in the month, under each of its
 *   days in the week; a night shift stays a label in the month; an all-day entry is
 *   on its own days whatever zone it is seen from.
 *
 * The pages, the site's answers and the tab's storage are stand-ins.
 *
 * @version 1.3
 */
import fs from 'fs';
import vm from 'vm';
import path from 'path';
import { fileURLToPath } from 'url';
import { miniDom, gate, listed } from '../lib/mini_dom.mjs';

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
function open(sessionStorage, config, form, post) {
	const { window, document, el, Event } = miniDom('https://site.test/profile/calendar');
	const make = document.createElement;
	document.createElement = (tag) => { const n = make(tag); n.style.setProperty = (k, v) => { n.style[k] = v; }; return n; };
	const box = (type, name, more) => { const n = el('input', { type, name, ...more }); n.type = type; return n; };
	const div = (id, more) => el('div', { id, ...more });
	const button = (id) => el('button', { id, type: 'button' });
	const lines = ['when', 'status', 'zone', 'repeats', 'calendar', 'location', 'link', 'notes'].map((n) => div('cal-popup-' + n));
	const picker = (ids) => el('div', { class: 'form-group' }, [el('select', { name: 'entry_calendar' }, ids.map((id) => el('option', { value: id }, ['Calendar ' + id])))]);
	const body = [div('cal-page-error', { hidden: true }), el('details', { id: 'cal-list' }, [el('summary'), el('ul', { id: 'cal-list-rows' }), button('cal-list-new')]),
		div('cal-popup', {}), div('cal-popup-title'), div('cal-popup-error'), button('cal-popup-edit'), button('cal-popup-delete'),
		button('cal-popup-more'), button('cal-popup-close'), el('div', { id: 'cal-popup-view' }, [...lines, div('cal-popup-locked')]),
		el('form', { id: 'cal-pop-form' }, [box('hidden', 'action'), box('hidden', 'entry_id'), box('text', 'entry_title'), box('date', 'entry_date'), box('date', 'entry_end_date'),
			box('checkbox', 'entry_all_day'), div('cal-pop-times'), box('time', 'entry_start'), box('time', 'entry_end'), box('text', 'entry_location'), box('checkbox', 'entry_blocks'), picker([])])];
	if (form) {
		const times = (name) => el('select', { name }, ['', '09:00:00', '09:30:00', '10:30:00', '11:00:00'].map((t) => el('option', { value: t }, [t || '--'])));
		body.push(el('form', { id: 'form1' }, [box('text', 'entry_title'), box('date', 'entry_date', { value: config.new_entry_date }), box('date', 'entry_end_date', { value: config.new_entry_date }), box('checkbox', 'entry_all_day'),
			times('entry_start'), times('entry_end'), box('text', 'entry_location'), box('checkbox', 'entry_blocks'), picker(['1', '2'])]));
	}
	const radio = (name, value, more) => box('radio', name, { value, ...more });
	const error = () => el('div', { class: 'cal-error', hidden: true });
	body.push(el('button', { id: 'imp', 'data-cal-import': true }),
		el('div', { id: 'cal-import-content', hidden: true }, [el('select', { id: 'import_into' }, [['', 'Choose a calendar'], ['new', 'New calendar']].map(([v, t]) => el('option', { value: v }, [t])))]),
		el('div', { id: 'cal-edit-content', hidden: true }, [el('h3', { id: 'cal-edit-title' }), error(), el('form', {}, [box('text', 'cal_name'), radio('cal_color', 'blue'), radio('cal_color', 'sky')])]),
		el('div', { id: 'cal-delete-content', hidden: true }, [el('h3', { id: 'cal-delete-title' }), error(),
			el('form', {}, [radio('del_entries', 'move'), radio('del_entries', 'delete'), el('div', { id: 'del_move_to_container' }, [el('select', { name: 'del_move_to' })])])]));
	body.forEach((n) => document.body.appendChild(n));
	// The kit's one dialog: whatever opens next throws out what it held.
	const held = el('dialog');
	document.body.appendChild(held);
	const put = (n) => { held.textContent = ''; if (n) { held.appendChild(n); } };
	const modal = { held, open: (content, o) => { put(content); modal.buttons = o.buttons; return { dialog: { close() {} }, content: held }; },
		confirm: (message, yes) => { put(null); modal.message = message; modal.yes = yes; } };
	window.joineryPageData = () => ({ tz: 'UTC', back_url: '/profile/calendar', colors: { blue: '#2563eb', sky: '#0369a1' }, occurrence_date: '', level_remaining: 0, new_entry_date: null, ...config });
	const joineryApi = { post: post || (async () => ({ entry: { notes: '', recurrence_description: '' } })), reportLink: () => null };
	vm.runInNewContext(pageSrc, { window, document, sessionStorage, joineryApi, joineryPageData: window.joineryPageData, JoineryModal: modal, CustomEvent: Event, Event, Intl, Date, URL, console, setTimeout });
	const field = (formId, name) => document.querySelector('#' + formId + ' [name="' + name + '"]');
	return { window, document, el, Event, field, modal };
}
const filled = (page) => ['entry_title', 'entry_location', 'entry_start', 'entry_end'].map((n) => page.field('form1', n).value)
	.concat(page.field('form1', 'entry_all_day').checked, page.field('form1', 'entry_blocks').checked);
const EMPTY = ['', '', '', '', false, false];
const datesIn = (page, formId) => [page.field(formId, 'entry_date').value, page.field(formId, 'entry_end_date').value];
/** A date set as a browser does it: the field is entered, its value is new, it says so. */
const setDate = (page, formId, name, value) => { const f = page.field(formId, name); f.focus(); f.value = value; f.dispatchEvent(new page.Event('change')); };
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

/** A day is clicked, an entry typed, and "More options" pressed. */
function typeAndGoOn(sessionStorage, viewer) {
	const page = open(sessionStorage, { viewer }, false);
	page.document.dispatchEvent(new page.Event('calendardayclick', { detail: { date: '2031-08-04', targetRect: { left: 0, top: 0, bottom: 0 } } }));
	page.field('cal-pop-form', 'entry_title').value = '9:15am Dentist, root canal';
	page.field('cal-pop-form', 'entry_title').dispatchEvent(new page.Event('input'));
	page.field('cal-pop-form', 'entry_end').value = '10:45';
	page.field('cal-pop-form', 'entry_end_date').value = '2031-08-06';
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
check(same(datesIn(page, 'form1'), ['2031-08-04', '2031-08-06']), 'and the end date', datesIn(page, 'form1'));
const starts = page.field('form1', 'entry_start').querySelectorAll('option').map((o) => o.textContent);
check(same(starts, ['--', '09:00:00', '9:15 AM', '09:30:00', '10:30:00', '11:00:00']), 'a time off the half hour takes its place in the list', starts);
check(same(tab.kept, {}), 'nothing of it is kept in the tab', tab.kept);
page = open(tab, { viewer: 7, new_entry_date: '2031-08-04' }, true);
check(same(filled(page), EMPTY) && same(datesIn(page, 'form1'), ['2031-08-04', '2031-08-04']), 'the same page opened again starts empty', filled(page));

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

// ---- the two dates of a form ----
for (const formId of ['cal-pop-form', 'form1']) {
	page = open(storage(), { viewer: 7, new_entry_date: '2031-08-04' }, true);
	if (formId === 'cal-pop-form') { page.document.dispatchEvent(new page.Event('calendardayclick', { detail: { date: '2031-08-04', targetRect: { left: 0, top: 0, bottom: 0 } } })); }
	const dates = () => datesIn(page, formId);
	check(same(dates(), ['2031-08-04', '2031-08-04']), formId + ': a new entry is on the day clicked', dates());
	setDate(page, formId, 'entry_date', '2031-08-29');
	check(same(dates(), ['2031-08-29', '2031-08-29']), 'a new start date takes the end date along', dates());
	setDate(page, formId, 'entry_end_date', '2031-09-02');
	check(same(dates(), ['2031-08-29', '2031-09-02']), 'a new end date leaves the start date', dates());
	setDate(page, formId, 'entry_date', '2031-12-30');
	check(same(dates(), ['2031-12-30', '2032-01-03']), 'moved again, it keeps its length, over the end of the year', dates());
	const typing = ['0002-12-30', '0020-12-30', '0203-12-30', '', '2032-12-30'].map((v) => { setDate(page, formId, 'entry_date', v); return dates()[1]; });
	check(same(typing, ['0003-01-03', '0021-01-03', '0204-01-03', '0204-01-03', '2033-01-03']), 'also while the year is being typed', typing);
	setDate(page, formId, 'entry_end_date', '');
	setDate(page, formId, 'entry_date', '2031-08-05');
	check(same(dates(), ['2031-08-05', '2031-08-05']), 'an emptied end date comes back as one day', dates());
}

// ---- what the quick form saves ----
for (const [label, title, allDay, want] of [
	['a trip', 'Trip', true, { date: '2031-08-04', end_date: '2031-08-06', title: 'Trip', all_day: true }],
	['a time typed before the title', '9:15am Conference', false, { date: '2031-08-04', end_date: '2031-08-06', title: 'Conference', start_time: '09:15', end_time: '10:15' }],
]) {
	let sent = null;
	page = open(storage(), { viewer: 7 }, false, async (action, body) => { sent = { action, ...body }; return {}; });
	page.document.dispatchEvent(new page.Event('calendardayclick', { detail: { date: '2031-08-04', targetRect: { left: 0, top: 0, bottom: 0 } } }));
	setDate(page, 'cal-pop-form', 'entry_end_date', '2031-08-06');
	page.field('cal-pop-form', 'entry_title').value = title;
	page.field('cal-pop-form', 'entry_all_day').checked = allDay;
	page.document.getElementById('cal-pop-form').dispatchEvent(new page.Event('submit'));
	check(sent && sent.action === 'calendar_entry_save' && Object.keys(want).every((k) => sent[k] === want[k]), label + ' is sent with both dates', sent);
}

// ---- cancelled and tentative ----
const item = (hour, title, status) => ({ start: '2031-08-04 ' + hour + ':00:00', end: '2031-08-04 ' + hour + ':30:00', title, status, color: '#2563eb', all_day: false, source_key: 'native:cal-' + hour, entry_id: 1 });
const items = [item('09', 'Standup', 'confirmed'), item('10', 'Lunch', 'cancelled'), item('11', 'Call', 'tentative')];
page = open(storage(), { viewer: 7 }, false);
const grid = page.el('div', { class: 'joinery-calgrid', id: 'g', 'data-view': 'month', 'data-initial': '2031-08-04', 'data-timezone': 'UTC' }, [
	page.el('script', { class: 'calgrid-items' }, [JSON.stringify(items)]), page.el('button', { class: 'calgrid-today' }), page.el('span', { class: 'calgrid-title' }),
	page.el('button', { class: 'calgrid-view', 'data-v': 'week' }), page.el('div', { class: 'calgrid-body' })]);
page.document.body.appendChild(grid);
vm.runInNewContext(gridSrc, { window: page.window, document: page.document, CustomEvent: page.Event, Intl, Date, JSON, console, joineryApi: { listed } });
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

// ---- entries over several days ----
/** A grid of its own on the page; `tz` is the reader's zone. */
function gridOf(list, initial, tz) {
	const p = open(storage(), { viewer: 7, tz: tz || 'UTC' }, false);
	const g = p.el('div', { class: 'joinery-calgrid', id: 'g', 'data-view': 'month', 'data-initial': initial, 'data-timezone': tz || 'UTC' }, [
		p.el('script', { class: 'calgrid-items' }, [JSON.stringify(list)]), p.el('button', { class: 'calgrid-today' }), p.el('span', { class: 'calgrid-title' }),
		p.el('button', { class: 'calgrid-view', 'data-v': 'week' }), p.el('div', { class: 'calgrid-body' })]);
	p.document.body.appendChild(g);
	vm.runInNewContext(gridSrc, { window: p.window, document: p.document, CustomEvent: p.Event, Intl, Date, JSON, console, joineryApi: { listed } });
	const shown = (c) => c.childNodes.filter((n) => n.nodeType === 3).map((n) => n.data).join('');
	const timeIn = (c) => (c.querySelector('.calgrid-chip-time') || { textContent: '' }).textContent;
	return { p, g, shown, timeIn,
		week: () => g.querySelector('.calgrid-view').click(),
		bars: () => g.querySelectorAll('.calgrid-bar').map((b) => [shown(b), 'row ' + b.style.gridRow, b.style.gridColumn, 'line ' + b.style['--line'],
			b.className.split(' ').filter((n) => n === 'is-from-before' || n === 'is-going-on').join(' ')].join(', ').replace(/, $/, '')),
		cells: () => g.querySelectorAll('.calgrid-cell'),
		// What each day of the week view lists: 'Mon 4': ['9:00 AM Trip', ...]
		days: () => Object.fromEntries(g.querySelectorAll('.calgrid-week-day').map((d) => [d.querySelector('.calgrid-week-date').textContent, d.querySelectorAll('.calgrid-chip').map((c) => (timeIn(c) + ' ' + shown(c)).trim())])) };
}
const allDay = (title, first, endDay, more) => ({ start: first + ' 00:00:00', end: endDay + ' 00:00:00', title, status: 'confirmed', all_day: true, timezone: 'UTC', source_key: 'native:cal-' + title, entry_id: 1, ...more });
const timed = (title, start, end, more) => ({ start, end, title, status: 'confirmed', all_day: false, source_key: 'native:cal-' + title, entry_id: 1, ...more });
// August 2031: the grid runs from Sunday, July 27 (row 2) to September 6 (row 7).
let m = gridOf([allDay('Trip', '2031-08-04', '2031-08-07')], '2031-08-04');
check(same(m.bars(), ['Trip, row 3, 2 / span 3, line 0']), 'a trip from Monday to Wednesday is one bar over three days', m.bars());
const bar = m.g.querySelector('.calgrid-bar');
check(bar.title === 'Trip \u00b7 August 4 to August 6' && bar.querySelector('.jy-sr-only').textContent === 'August 4 to August 6: ', 'its days are in the tooltip and read out', [bar.title, bar.textContent]);
const room = (i) => { const r = m.cells()[i].querySelector('.calgrid-bars'); return r ? r.style['--lines'] : 0; };
check(same([7, 8, 9, 10, 11].map(room), [0, 1, 1, 1, 0]), 'the days under it leave a line free, the others none', [7, 8, 9, 10, 11].map(room));
check(m.cells().every((c, i) => c.style.gridRow === String(2 + Math.floor(i / 7)) && c.style.gridColumn === String(i % 7 + 1)), 'every day has its place written out');
const inOrder = m.g.querySelector('.calgrid-grid').children;
check(inOrder.indexOf(bar) === inOrder.indexOf(m.cells()[7]) - 1, 'the bar stands between the week before and its own', inOrder.indexOf(bar));
let opened = null;
m.p.document.addEventListener('calendarchipclick', (ev) => { opened = ev.detail.item.title; });
bar.click();
check(opened === 'Trip', 'a click on it opens the entry', opened);

m = gridOf([allDay('Leave', '2031-07-20', '2031-08-12'), timed('Fair', '2031-08-08 09:00:00', '2031-08-11 17:00:00')], '2031-08-04');
check(same(m.bars(), ['Leave, row 2, 1 / span 7, line 0, is-from-before is-going-on', 'Leave, row 3, 1 / span 7, line 0, is-from-before is-going-on', 'Fair, row 3, 6 / span 2, line 1, is-going-on',
	'Leave, row 4, 1 / span 2, line 0, is-from-before', 'Fair, row 4, 1 / span 2, line 1, is-from-before']), 'begun before the month and over the end of a week, a bar goes on in the next; two at once take two lines', m.bars());
const fair = m.g.querySelectorAll('.calgrid-bar').filter((b) => m.shown(b) === 'Fair').map(m.timeIn);
check(same(fair, ['9:00 AM', '']), 'the start time is on the first piece only', fair);

m = gridOf([allDay('Short', '2031-08-04', '2031-08-06'), allDay('Long', '2031-08-04', '2031-08-09'), allDay('Late', '2031-08-06', '2031-08-08'), allDay('One', '2031-08-05', '2031-08-06')], '2031-08-04');
check(same(m.bars(), ['Long, row 3, 2 / span 5, line 0', 'Short, row 3, 2 / span 2, line 1', 'Late, row 3, 4 / span 2, line 1']), 'the longest is on top, and a line that is free again is used', m.bars());
check(m.cells()[9].querySelectorAll('.calgrid-chip').map(m.shown).join() === 'One', 'a one-day entry is a label in its day');

const night = timed('Shift', '2031-08-04 22:00:00', '2031-08-05 06:00:00'), party = timed('Party', '2031-08-06 20:00:00', '2031-08-07 00:00:00');
const fairWeek = timed('Fair', '2031-08-05 09:00:00', '2031-08-07 17:00:00');
m = gridOf([night, party, fairWeek, allDay('Trip', '2031-08-07', '2031-08-09')], '2031-08-04');
check(same(m.bars(), ['Fair, row 3, 3 / span 3, line 0', 'Trip, row 3, 5 / span 2, line 1']), 'a night shift is no bar', m.bars());
check([8, 9, 10, 11].map((i) => m.cells()[i].querySelectorAll('.calgrid-chip').map(m.shown).join()).join('|') === 'Shift||Party|', 'it is a label on the day it starts, as is a party that ends at midnight');
m.week();
check(same(m.days(), { 'Sun 3': [], 'Mon 4': ['10:00 PM Shift'], 'Tue 5': ['until 6:00 AM Shift', '9:00 AM Fair'], 'Wed 6': ['All day Fair', '8:00 PM Party'],
	'Thu 7': ['until 5:00 PM Fair', 'All day Trip'], 'Fri 8': ['All day Trip'], 'Sat 9': [] }), 'the week has each under each of its days, with what is true of that day', m.days());

// January 12 in New York is 05:00 to 05:00 UTC.
const ny = { start: '2031-01-12 05:00:00', end: '2031-01-13 05:00:00', title: 'Holiday', all_day: true, timezone: 'America/New_York', source_key: 'native:cal-9', entry_id: 9 };
for (const tz of ['America/Los_Angeles', 'Europe/Berlin', 'Asia/Tokyo']) {
	m = gridOf([ny], '2031-01-12', tz);
	const on = m.cells().filter((c) => c.querySelector('.calgrid-chip')).map((c) => c.querySelector('.calgrid-daynum').textContent);
	check(same(on, ['12']) && m.bars().length === 0, 'an all-day January 12 of New York is on the 12th in ' + tz, [on, m.bars()]);
	m.g.querySelector('.calgrid-chip').click();
	const when = m.p.document.getElementById('cal-popup-when').textContent;
	check(/Jan 12 · All day$/.test(when), 'and its details say so', when);
}
m = gridOf([{ ...ny, timezone: 'Mars/Olympus' }, { ...ny, timezone: null }], '2031-01-12', 'America/New_York');
check(m.cells().filter((c) => c.querySelectorAll('.calgrid-chip').length === 2).length === 1, 'with no zone, or an unknown one, it is read in the calendar\'s');
m = gridOf([timed('Nothing', '2031-08-04 00:00:00', '2031-08-04 00:00:00'), timed('Open', '2031-08-05 09:00:00', null)], '2031-08-04');
check(m.cells()[8].querySelectorAll('.calgrid-chip').length === 1 && m.cells()[9].querySelectorAll('.calgrid-chip').length === 1 && m.g.querySelectorAll('.calgrid-chip').length === 2, 'one that ends when it starts, or has no end, is on the day it starts');

const dayFromNow = (n) => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);
m = gridOf([allDay('Under way', dayFromNow(-2), dayFromNow(1)), allDay('Over', dayFromNow(-3), dayFromNow(0))], dayFromNow(0));
const gray = (title) => m.g.querySelectorAll('.calgrid-chip').filter((c) => m.shown(c) === title).map((c) => c.classList.contains('is-past'));
check(gray('Under way').length > 0 && !gray('Under way').includes(true), 'an all-day entry is not past on its last day', gray('Under way'));
check(gray('Over').length > 0 && !gray('Over').includes(false), 'and is the day after', gray('Over'));

// ---- the list of calendars ----
const calendars = (...hidden) => ({ calendars: ['Mine', 'Work', 'Home'].map((name, i) => ({ id: i + 1, name, color: 'blue', hex: '#00000' + i, hidden: hidden.includes(i + 1), is_default: i === 0, entries: 0 })),
	sources: [{ key: 'boards', name: 'Boards', hex: '#0f766e', hidden: false }] });
/** The site, answering when told to. */
const site = () => {
	const asked = [];
	const post = (action, body) => new Promise((ok, no) => asked.push({ action, body, ok: async (d) => { ok(d); await settle(); }, no: async (message) => { no(new Error(message)); await settle(); } }));
	return { asked, post, listed };
};
let server = site();
page = open(storage(), { viewer: 7, list: calendars() }, false, server.post);
const boxes = () => page.document.querySelectorAll('#cal-list-rows input');
const ticked = () => boxes().map((b) => b.checked);
const press = async (i) => { const b = boxes()[i]; b.checked = !b.checked; b.dispatchEvent(new page.Event('change')); await settle(); };
const rows = page.document.querySelectorAll('.cal-list-row').map((r) => r.textContent);
check(rows.length === 4 && rows[0].startsWith('MineDefault') && rows[3] === 'Boards' && same(ticked(), [true, true, true, true]), 'each calendar and each other source has a row, the default says so', rows);
check(!/Delete|Make default/.test(rows[0]) && /Delete/.test(rows[1]) && /Make default/.test(rows[1]), 'the default has no Delete, the others do', rows);
let redrawn = 0;
page.window.addEventListener('calendarentrychanged', () => { redrawn++; });
await press(1); await press(2); await press(3);
check(server.asked.length === 1 && same(server.asked[0].body, { calendar_id: 2, hidden: true }), 'three boxes cleared quickly: one change goes out', server.asked);
await server.asked[0].ok(calendars(2));
check(server.asked.length === 2 && same(server.asked[1].body, { calendar_id: 3, hidden: true }), 'the next after its reply');
check(same(ticked(), [true, false, false, false]) && redrawn === 0, 'whose older list does not tick the others again', ticked());
await server.asked[1].ok(calendars(2, 3));
check(server.asked[2] && server.asked[2].action === 'calendar_source_save' && same(server.asked[2].body, { source: 'boards', hidden: true }), 'then the source');
await server.asked[2].no('Not today.');
const problem = page.document.getElementById('cal-page-error');
check(same(ticked(), [true, false, false, true]) && redrawn === 1, 'the last reply draws the list and the grid, once; a refused box comes back', [ticked(), redrawn]);
check(!problem.hidden && problem.textContent === 'Not today.', 'and the page says why', problem.textContent);

const dayClick = () => page.document.dispatchEvent(new page.Event('calendardayclick', { detail: { date: '2031-08-04', targetRect: { left: 0, top: 0, bottom: 0 } } }));
dayClick();
const pick = page.field('cal-pop-form', 'entry_calendar');
check(!pick.parentNode.hidden && pick.value === '1' && pick.querySelectorAll('option').length === 3, 'a new entry asks which calendar, the default picked', pick.value);
const only = calendars();
only.calendars = only.calendars.slice(0, 1);
tab = storage();
page = open(tab, { viewer: 7, list: only }, false);
dayClick();
check(page.field('cal-pop-form', 'entry_calendar').parentNode.hidden === true, 'not a member with one calendar');
page = open(tab, { viewer: 7, list: calendars() }, false);
dayClick();
page.field('cal-pop-form', 'entry_calendar').value = '2';
page.document.getElementById('cal-popup-more').click();
page = open(tab, { viewer: 7, new_entry_date: '2031-08-04', list: calendars() }, true);
check(page.field('form1', 'entry_calendar').value === '2', '"More options" takes the calendar along', page.field('form1', 'entry_calendar').value);
const view = (it) => { page.document.dispatchEvent(new page.Event('calendarchipclick', { detail: { item: it, targetRect: { left: 0, top: 0, bottom: 0 } } })); return page.document.getElementById('cal-popup-calendar'); };
check(view({ ...items[0], calendar_id: 3 }).textContent === 'Calendar: Home', 'the view popover names the calendar');
page = open(storage(), { viewer: 7, list: only }, false);
check(view({ ...items[0], calendar_id: 1 }).hidden === true, 'unless there is only one');

// ---- the forms the kit's one dialog holds, in turn ----
server = site();
const some = calendars();
some.calendars[1].entries = 2;
page = open(storage(), { viewer: 7, list: some }, false, server.post);
const { held } = page.modal;
const act = (row, label) => page.document.querySelectorAll('.cal-list-row')[row].querySelectorAll('button').find((b) => b.textContent.startsWith(label)).click();
const answer = (label) => page.modal.buttons.find((b) => b.label === label).onClick();
const entriesRadio = (value) => held.querySelectorAll('[name="del_entries"]').find((r) => r.attrs.value === value);
const other = () => act(2, 'Delete');
page.document.getElementById('cal-list-new').click();
check(held.textContent.startsWith('New calendar'), 'New calendar opens its form', held.textContent);
other();
check(page.modal.message === 'Delete the calendar Home? It has no entries.' && held.textContent === '', 'an empty calendar is a plain question');
page.modal.yes();
await settle();
check(same(server.asked[0].body, { calendar_id: 3, entries: 'move', move_to: 1 }), 'whose answer moves what the page did not know of to the default, and deletes no entry', server.asked[0].body);
await server.asked[0].ok(some);
act(1, 'Edit');
check(held.textContent.startsWith('Edit calendar') && held.querySelector('[name="cal_name"]').value === 'Work', 'after another dialog Edit opens the form again', held.textContent);
act(1, 'Delete');
check(held.textContent.startsWith('Delete Work? It has 2 entries.') && held.querySelectorAll('[name="del_move_to"] option').map((o) => o.textContent).join() === 'Mine,Home', 'and Delete asks where its entries go', held.textContent);
entriesRadio('move').checked = false;
entriesRadio('delete').checked = true;
other();
let found = null;
page.document.getElementById('cal-list-new').click();
page.document.addEventListener('change', (ev) => { if (ev.target.attrs.name === 'del_entries') { found = [ev.target.attrs.value, !!page.document.getElementById('del_move_to_container')]; } });
act(1, 'Delete');
check(entriesRadio('move').checked && !entriesRadio('delete').checked && same(found, ['move', true]), 'asked again it starts on "move", and the rule that shows the choice finds its field', found);
page.document.getElementById('imp').click();
other();
page.document.getElementById('cal-list-new').click();
held.querySelector('[name="cal_name"]').value = 'Trips';
answer('Create');
await settle();
const more = calendars();
more.calendars.push({ ...more.calendars[1], id: 4, name: 'Trips' });
await server.asked[1].ok(more);
page.document.getElementById('imp').click();
check(held.querySelectorAll('#import_into option').map((o) => o.textContent).join() === 'Choose a calendar,Mine,Work,Home,Trips,New calendar', 'a calendar made meanwhile is a choice of the import', held.textContent);

// ---- two replies from the feed ----
server = site();
const fed = page.el('div', { class: 'joinery-calgrid', id: 'fed', 'data-view': 'month', 'data-initial': '2031-08-04', 'data-timezone': 'UTC', 'data-feed': 'calendar_feed' }, [
	page.el('button', { class: 'calgrid-today' }), page.el('span', { class: 'calgrid-title' }), page.el('div', { class: 'calgrid-body' })]);
page.document.body.appendChild(fed);
vm.runInNewContext(gridSrc, { window: page.window, document: page.document, CustomEvent: page.Event, Intl, Date, JSON, console, joineryApi: server });
page.window.dispatchEvent(new page.Event('calendarentrychanged'));
const drawn = () => fed.querySelectorAll('.calgrid-chip').map((c) => c.textContent.replace(/^.*(AM|PM)/, ''));
await server.asked[1].ok({ items: [item('09', 'Newer', 'confirmed')] });
await server.asked[0].ok({ items: [item('09', 'Older', 'confirmed')] });
check(same(drawn(), ['Newer']), 'an older reply that comes in late is not drawn', drawn());
await settle();

const css = read('assets/css/joinery-styles.css');
check(/\.calgrid-chip\.is-cancelled \{[^}]*text-decoration: line-through/.test(css), 'cancelled is struck through');
check(/\.calgrid-chip\.is-tentative \{[^}]*border: 1px dashed/.test(css), 'tentative has a dashed outline');
finish();
