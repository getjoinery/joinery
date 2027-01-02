<?php
/** @joinery-test
 * name: slot_picker_month
 * tier: safe
 * parallel: true
 * env: any
 * needs: [node]
 */
/**
 * PURPOSE: the booking time picker shows every open time of the month it shows.
 *
 * Times come in UTC; the days are days where the visitor is. In Los Angeles the
 * evening of January 31 is already February in UTC, so a picker that asked for
 * the UTC month alone showed no evening times on the last day.
 *
 * What is pinned, by running assets/js/slot-picker.js under node against a
 * small stand-in page and a stand-in slot list:
 *   - the times of the last evening are shown on the last day of the month
 *   - no day of a neighbouring month is opened, or shown as one of this month's
 *   - it opens on the visitor's own month when the page names no date
 *   - "next month" on the 31st is the next month, not the one after it
 *
 * Run:  php tests/unit/slot_picker_month_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$driver = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const src = fs.readFileSync(process.argv[2], 'utf8');

function makeElement() {
	return {
		className: '', textContent: '', dataset: {}, children: [], listeners: {}, value: '',
		classList: { add() {}, remove() {} },
		set innerHTML(v) { this.children = []; },
		appendChild(c) { this.children.push(c); return c; },
		addEventListener(t, fn) { this.listeners[t] = fn; },
		querySelectorAll() { return []; },
	};
}

/** A picker opened at `now` by a visitor in `tz`. Slots: one every hour from 9 to 23, where the visitor is. */
async function open(now, tz, initial) {
	const parts = {};
	const nav = [-1, 1].map(dir => { const b = makeElement(); b.dataset.dir = String(dir); return b; });
	const root = makeElement();
	root.dataset = { slots: '/api/v1/action/bookings/booking_slots?slug=x' };
	if (initial) { root.dataset.initial = initial; }
	root.querySelector = sel => parts[sel] = parts[sel] || makeElement();
	root.querySelectorAll = sel => sel === '.slotpick-nav' ? nav : [];
	const asked = [];
	class FixedDate extends Date {
		constructor(...a) { if (a.length) { super(...a); } else { super(now); } }
		static now() { return new Date(now).getTime(); }
	}
	const hour = new Intl.DateTimeFormat('en-GB', { timeZone: tz, hour: '2-digit' });
	const ctx = {
		window: {}, Date: FixedDate, Intl, URLSearchParams, CustomEvent: class {}, console,
		document: { readyState: 'complete', querySelectorAll: () => [root], getElementById: () => root, createElement: makeElement, addEventListener() {} },
		joineryBrowserZone: () => tz,
		joineryApi: { listed: (list, name) => name.split('/action/').pop().split('?')[0], post: async (url, body) => {
			asked.push(body);
			const slots = [];
			const stop = new Date(body.end.replace(' ', 'T') + 'Z');
			for (let t = new Date(body.start.replace(' ', 'T') + 'Z'); t < stop; t = new Date(t.getTime() + 3600000)) {
				if (parseInt(hour.format(t), 10) >= 9) { slots.push({ start: t.toISOString().slice(0, 19).replace('T', ' ') }); }
			}
			return { slots };
		} },
	};
	root.id = 'p1';
	vm.createContext(ctx);
	vm.runInContext(src, ctx);
	const settle = () => new Promise(r => setTimeout(r, 5));
	await settle();
	const read = () => ({
		month: parts['.slotpick-month'].textContent,
		openDays: parts['.slotpick-grid'].children.filter(b => (b.className || '').includes('has-slots')).map(b => b.textContent),
		label: parts['.slotpick-daylabel'].textContent,
		times: parts['.slotpick-timelist'].children.length,
	});
	return {
		read,
		async day(n) { parts['.slotpick-grid'].children.find(b => b.textContent === n).listeners.click(); return read(); },
		async next() { nav[1].listeners.click(); await settle(); return read(); },
	};
}

(async () => {
	const out = {};
	const la = await open('2027-01-10T20:00:00Z', 'America/Los_Angeles', '2027-01-10');
	out.la = la.read();
	out.laLast = await la.day(31);
	out.laNext = await la.next();
	const sydney = await open('2027-01-10T20:00:00Z', 'Australia/Sydney', '2027-01-10');
	out.sydneyFirst = await sydney.day(1);
	const evening = await open('2027-02-01T03:00:00Z', 'America/Los_Angeles');
	out.evening = evening.read();
	const last = await open('2027-01-31T20:00:00Z', 'America/Los_Angeles', '2027-01-31');
	out.afterThe31st = (await last.next()).month;
	console.log(JSON.stringify(out));
})();
JS;

$dir = harness_scratch_dir('slot_picker');
$file = $dir . '/driver.js';
file_put_contents($file, $driver);
// The zone of the machine that runs this is not the visitor's: hold it still.
$raw = (string)shell_exec('TZ=UTC node ' . escapeshellarg($file) . ' ' . escapeshellarg(PathHelper::getIncludePath('assets/js/slot-picker.js')) . ' 2>&1');
$got = json_decode(trim($raw), true);
check(is_array($got), 'the picker runs', substr($raw, 0, 400));
if (is_array($got)) {
	section('In Los Angeles, January');
	check($got['la']['month'] === 'January 2027' && $got['la']['openDays'] === range(1, 31), 'every day of the month has times', json_encode($got['la']));
	check($got['la']['label'] !== '' && strpos($got['la']['label'], 'January 1') !== false, 'it opens on the first of them, not on a December day', $got['la']['label']);
	check($got['laLast']['times'] === 15, 'the 31st has its evening times too', $got['laLast']['times'] . ' times, 15 wanted');
	check($got['laNext']['month'] === 'February 2027' && strpos($got['laNext']['label'], 'February 1') !== false,
		'the next month opens on a day of its own', json_encode($got['laNext']));
	section('In Sydney');
	check($got['sydneyFirst']['times'] === 15, 'the 1st has its morning times', $got['sydneyFirst']['times'] . ' times, 15 wanted');
	section('The month shown');
	check($got['evening']['month'] === 'January 2027', 'with no date named: the visitor\'s own month, on an evening that is February in UTC', $got['evening']['month']);
	check($got['afterThe31st'] === 'February 2027', 'the month after January, asked on the 31st, is February', $got['afterThe31st']);
}

harness_finish();
