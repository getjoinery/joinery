/**
 * assets/js/joinery-poll.js under Node: what a loop does when its tab is
 * hidden. By default it stops its timer and catches up on return. With
 * pauseWhenHidden: false it keeps asking, which a live session needs (a call
 * goes on while its tab is in the background).
 *
 * @version 1.0
 */
import fs from 'fs';
import vm from 'vm';
import path from 'path';
import { fileURLToPath } from 'url';

const here = path.dirname(fileURLToPath(import.meta.url));
const src = fs.readFileSync(path.join(here, '../../assets/js/joinery-poll.js'), 'utf8');
let failed = 0;
function check(ok, label) { console.log((ok ? 'PASS: ' : 'FAIL: ') + label); if (!ok) failed++; }

function run(options) {
	let posts = 0;
	const handlers = {};
	const timers = [];
	const doc = { hidden: false, addEventListener: (t, f) => { handlers[t] = f; }, removeEventListener() {} };
	const ctx = {
		window: { joineryApi: { post: () => { posts++; return Promise.resolve({}); } } },
		document: doc,
		setTimeout: (f) => { timers.push(f); return timers.length; },
		clearTimeout: (id) => { timers[id - 1] = null; },
		parseInt, Math, Promise,
	};
	vm.createContext(ctx);
	vm.runInContext(src, ctx);
	const loop = ctx.window.joineryPoll.create(Object.assign({ action: 'x', interval: 1000 }, options));
	loop.start();
	const tickAll = () => new Promise((r) => setImmediate(r));
	return { doc, handlers, timers, loop, posts: () => posts, tickAll };
}

// Default: hiding the tab stops the clock, returning asks at once.
let t = run({});
await t.tickAll();
t.doc.hidden = true; t.handlers.visibilitychange();
check(t.timers.filter(Boolean).length === 0, 'default: a hidden tab has no timer armed');
t.doc.hidden = false; t.handlers.visibilitychange();
await t.tickAll();
check(t.posts() === 2, 'default: returning to the tab asks at once');

// pauseWhenHidden: false: the loop goes on in a hidden tab.
t = run({ pauseWhenHidden: false });
await t.tickAll();
t.doc.hidden = true; t.handlers.visibilitychange();
const armed = t.timers.filter(Boolean);
check(armed.length === 1, 'keep-going: the timer stays armed when the tab is hidden');
armed[0](); await t.tickAll();
check(t.posts() === 2, 'keep-going: the next tick asks while hidden');
check(t.timers.filter(Boolean).length >= 1, 'keep-going: and arms the one after it');

if (failed) { console.log(failed + ' failed'); process.exit(1); }
console.log('all passed');
