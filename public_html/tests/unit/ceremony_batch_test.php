<?php
/** @joinery-test
 * name: ceremony_batch
 * tier: safe
 * parallel: true
 * env: any
 * needs: [node]
 */
/**
 * The progress row a level change leaves running (assets/js/ceremony-batch.js),
 * run under node against a small stand-in card.
 *
 *  - It counts down, asks again while work is left, and ends on the total.
 *  - The total is what was converted, or the server's own where the card names
 *    a totalKey: a raise seals send attempts with the messages, and says how
 *    many messages are sealed.
 *  - A pass that converts nothing while work is left stops it.
 *
 * Run:  php tests/unit/ceremony_batch_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$driver = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const src = fs.readFileSync(process.argv[2], 'utf8');

async function run(config, answers) {
	const said = [];
	const text = { set textContent(v) { said.push(v); } };
	const dot = { state: '', setAttribute(k, v) { this.state = v; } };
	const card = {
		dataset: {},
		getAttribute() { return JSON.stringify(config); },
		querySelector(sel) { return sel === '[data-ceremony-dot]' ? dot : (sel === '[data-ceremony-text]' ? text : null); },
		querySelectorAll() { return []; },
		dispatchEvent() {},
	};
	let asked = 0;
	const window = { joineryApi: { listed: (list, name) => name.split('/action/').pop().split('?')[0], post() { return Promise.resolve(answers[asked++]); } } };
	const document = { readyState: 'complete', querySelectorAll() { return [card]; } };
	vm.runInNewContext(src, { window, document, CustomEvent: function () {}, Object, String, Number, JSON, parseInt });
	for (let i = 0; i < 20; i++) await Promise.resolve();
	return { said, asked, dot: dot.state };
}

(async () => {
	const labels = { working: '{remaining} left', done: '{total} message{s:total} sealed', none: 'none', stuck: '{remaining} stuck' };
	const base = { action: 'mailbox/seal_batch', remaining: 5, doneTotal: 2, doneKey: 'sealed', labels };
	const passes = [{ sealed: 4, remaining: 1, sealed_total: 2 }, { sealed: 1, remaining: 0, sealed_total: 3 }];
	process.stdout.write(JSON.stringify({
		own: await run(base, passes),
		server: await run(Object.assign({ totalKey: 'sealed_total' }, base), passes),
		none: await run(Object.assign({ totalKey: 'sealed_total' }, base), [{ sealed: 5, remaining: 0, sealed_total: 0 }]),
		stuck: await run(base, [{ sealed: 0, remaining: 5 }]),
	}));
})();
JS;

$dir = harness_scratch_dir('ceremony_batch');
file_put_contents("$dir/driver.js", $driver);
$raw = (string)shell_exec('node ' . escapeshellarg("$dir/driver.js") . ' '
	. escapeshellarg(PathHelper::getIncludePath('assets/js/ceremony-batch.js')) . ' 2>&1');
$r = json_decode($raw, true);

section('The row counts down to its total');
check(is_array($r), 'the loop runs under node', $raw);
$r = is_array($r) ? $r : array();
check(($r['own']['said'] ?? null) === array('5 left', '1 left', '7 messages sealed') && ($r['own']['asked'] ?? 0) === 2,
	'it counts down, and adds what each pass converted to the total', json_encode($r['own'] ?? null));
check(($r['server']['said'] ?? null) === array('5 left', '1 left', '3 messages sealed'),
	'a card that names the server\'s own total ends on that', json_encode($r['server'] ?? null));
check(($r['none']['said'] ?? null) === array('5 left', 'none'), 'also when it is none', json_encode($r['none'] ?? null));
check(($r['stuck']['said'] ?? null) === array('5 left', '5 stuck') && ($r['stuck']['asked'] ?? 0) === 1 && ($r['stuck']['dot'] ?? '') === 'error',
	'a pass that converts nothing stops it', json_encode($r['stuck'] ?? null));

harness_finish();
?>
