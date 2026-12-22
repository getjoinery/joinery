<?php
/** @joinery-test
 * name: passkeys_js_words
 * tier: safe
 * parallel: true
 * env: any
 * needs: [node]
 * covers: [public_html/assets/js/passkeys.js, public_html/assets/js/admin-passkey-lab.js, public_html/assets/js/passkey-pages.js]
 */
/**
 * PURPOSE: what a person reads when the browser refuses a passkey prompt
 * (assets/js/passkeys.js). A dismissed prompt and a device that already holds
 * a passkey are said in plain words; the error keeps its name, and the
 * browser's own words go to the server's report and stay on as the cause.
 *
 * Runs the real file under node with a stand-in browser.
 *
 * Run:  php tests/unit/passkeys_js_words_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$driver = <<<'JS'
const fs = require('fs'), vm = require('vm');
const RAW = 'The operation either timed out or was not allowed. See: https://www.w3.org/TR/webauthn-2/#x.';
const out = {};
(async () => {
  for (const name of ['NotAllowedError', 'InvalidStateError', 'SecurityError']) {
    for (const call of ['register', 'authenticate', 'derive']) {
      const reports = [];
      const refuse = async () => { const e = new Error(RAW); e.name = name; throw e; };
      const window = { PublicKeyCredential: function () {} };
      const box = { window, navigator: { credentials: { create: refuse, get: refuse } }, performance, console, Uint8Array, atob, btoa, setTimeout,
        location: { pathname: '/p' },
        document: { cookie: '', hasFocus: () => true, visibilityState: 'visible', querySelector: () => null, addEventListener: () => {} },
        fetch: async (u, o) => { reports.push(JSON.parse(o.body)); return {}; } };
      vm.runInNewContext(fs.readFileSync(process.argv[2], 'utf8'), box);
      try { await window.JoineryPasskeys[call]({ challenge: 'AAAA', rp: { id: 'x' }, user: { id: 'AAAA', name: 'a', displayName: 'a' }, pubKeyCredParams: [], allowCredentials: [], excludeCredentials: [] }); }
      catch (e) { out[name + ' ' + call] = { name: e.name, message: e.message, cause: e.cause ? e.cause.message : null, report: reports[0] || null }; }
    }
  }
  console.log(JSON.stringify({ raw: RAW, out }));
})();
JS;
$file = tempnam(sys_get_temp_dir(), 'pkw');
file_put_contents($file, $driver);
harness_defer(function () use ($file) { @unlink($file); });
$said = json_decode((string)shell_exec('node ' . escapeshellarg($file) . ' ' . escapeshellarg(PathHelper::getIncludePath('assets/js/passkeys.js')) . ' 2>&1'), true);

section('What the page is given');
check(is_array($said) && count($said['out']) === 9, 'every call was refused by the stand-in browser');
foreach ((array)($said['out'] ?? array()) as $case => $e) {
	list($name, $call) = explode(' ', $case);
	$want = $name === 'NotAllowedError' ? 'The passkey prompt was cancelled or timed out. Try again.'
		: ($name === 'InvalidStateError' && $call === 'register' ? 'This device already has a passkey for this account.' : $said['raw']);
	check($e['name'] === $name && $e['message'] === $want, $case . ': ' . ($want === $said['raw'] ? 'left as the browser said it' : 'in plain words, its name kept'), $e['name'] . ': ' . $e['message']);
	check($want === $said['raw'] ? $e['cause'] === null : $e['cause'] === $said['raw'], $case . ': the browser\'s error is the cause where the words changed', (string)$e['cause']);
	check(($e['report']['error_message'] ?? '') === substr($said['raw'], 0, 140) && ($e['report']['error_name'] ?? '') === $name, $case . ': the report carries the browser\'s words');
}
check(strpos((string)file_get_contents(PathHelper::getIncludePath('assets/js/admin-passkey-lab.js')), 'err.cause') !== false, 'the passkey lab shows the cause');

harness_finish();
